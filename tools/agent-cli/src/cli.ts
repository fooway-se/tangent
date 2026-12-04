import type { AgentIssue, AgentProject, TangentClient } from './client.js';

export interface CliStreams {
  stdout: (text: string) => void;
  stderr: (text: string) => void;
}

const USAGE = [
  'Usage:',
  '  tangent projects',
  '  tangent issues <project-id>',
  '  tangent show <issue-id>',
  '  tangent run <issue-id>',
  '  tangent help',
  '',
].join('\n');

export interface RunConfirmation {
  issue: AgentIssue;
  workingDirectory: string;
  hasUncommittedChanges: boolean;
}

export interface CodexRunResult {
  exitCode: number;
  output: string;
}

export interface RunOptions extends Omit<RunConfirmation, 'issue'> {
  confirm: (context: RunConfirmation) => Promise<boolean>;
  runCodex: (prompt: string, workingDirectory: string) => Promise<CodexRunResult>;
}

export async function runCli(
  args: string[],
  client: TangentClient,
  streams: CliStreams,
  runOptions?: RunOptions,
): Promise<number> {
  const [command, ...parameters] = args;
  if (command === 'help' || command === '--help' || command === '-h') {
    streams.stdout(USAGE);
    return 0;
  }

  if (command === 'projects' && parameters.length === 0) {
    try {
      const { projects } = await client.listProjects();
      streams.stdout(formatProjects(projects));
      return 0;
    } catch (error) {
      streams.stderr(`Error: ${safeInline(errorMessage(error))}\n`);
      return 1;
    }
  }

  if (command === 'issues' && parameters.length === 1) {
    const projectId = parsePositiveId(parameters[0]);
    if (projectId === undefined) return usageError(streams, 'Project ID must be a positive integer.');
    try {
      const { issues } = await client.listIssues(projectId);
      streams.stdout(formatIssues(issues));
      return 0;
    } catch (error) {
      streams.stderr(`Error: ${safeInline(errorMessage(error))}\n`);
      return 1;
    }
  }

  if (command === 'show' && parameters.length === 1) {
    const issueId = parsePositiveId(parameters[0]);
    if (issueId === undefined) return usageError(streams, 'Issue ID must be a positive integer.');
    try {
      const { issue } = await client.getIssue(issueId);
      streams.stdout(formatIssue(issue));
      return 0;
    } catch (error) {
      streams.stderr(`Error: ${safeInline(errorMessage(error))}\n`);
      return 1;
    }
  }

  if (command === 'run' && parameters.length === 1) {
    const issueId = parsePositiveId(parameters[0]);
    if (issueId === undefined) return usageError(streams, 'Issue ID must be a positive integer.');
    if (runOptions === undefined) {
      streams.stderr('The local Codex runner is unavailable.\n');
      return 1;
    }
    return runIssue(issueId, client, streams, runOptions);
  }

  return usageError(streams, command === undefined ? 'Choose a command.' : 'Unknown command or invalid arguments.');
}

async function runIssue(
  issueId: number,
  client: TangentClient,
  streams: CliStreams,
  options: RunOptions,
): Promise<number> {
  let issue: AgentIssue;
  try {
    ({ issue } = await client.getIssue(issueId));
  } catch (error) {
    streams.stderr(`Error: ${safeInline(errorMessage(error))}\n`);
    return 1;
  }

  if (issue.status === 'done' || issue.status === 'cancelled') {
    streams.stderr(`Issue #${issueId} is completed or cancelled and cannot be run.\n`);
    return 2;
  }

  let confirmed: boolean;
  try {
    confirmed = await options.confirm({
      issue,
      workingDirectory: options.workingDirectory,
      hasUncommittedChanges: options.hasUncommittedChanges,
    });
  } catch (error) {
    streams.stderr(`Error: ${safeInline(errorMessage(error))}\n`);
    return 1;
  }
  if (!confirmed) {
    streams.stdout('Run cancelled.\n');
    return 0;
  }

  try {
    await client.updateStatus(issueId, 'doing');
  } catch (error) {
    streams.stderr(`Could not mark issue as doing: ${safeInline(errorMessage(error))}\n`);
    return 1;
  }

  streams.stdout(`Starting Codex for issue #${issueId}.\n`);
  let result: CodexRunResult;
  try {
    result = await options.runCodex(createCodexPrompt(issue), options.workingDirectory);
  } catch (error) {
    const detail = `Codex could not start: ${errorMessage(error)}`;
    await reportRunFailure(issueId, detail, client, streams);
    streams.stderr(`${safeInline(detail)}\n`);
    return 1;
  }

  if (result.exitCode !== 0) {
    const detail = `Codex exited with code ${result.exitCode}.`;
    await reportRunFailure(issueId, `${detail}\n\n${result.output}`, client, streams);
    streams.stderr(`${detail} Issue #${issueId} remains in doing.\n`);
    return 1;
  }

  let commentFailed = false;
  try {
    await client.addComment(issueId, reportBody(`Codex completed issue #${issueId}.`, result.output));
  } catch (error) {
    commentFailed = true;
    streams.stderr(`Could not post the Codex summary: ${safeInline(errorMessage(error))}\n`);
  }

  try {
    await client.updateStatus(issueId, 'testing');
  } catch (error) {
    streams.stderr(`Codex finished, but the issue could not be moved to testing: ${safeInline(errorMessage(error))}\n`);
    return 1;
  }

  streams.stdout(`Issue #${issueId} moved to testing for review.\n`);
  return commentFailed ? 1 : 0;
}

function createCodexPrompt(issue: AgentIssue): string {
  const task = {
    id: issue.id,
    project_id: issue.project_id,
    title: issue.title,
    description: issue.description,
    context: issue.context,
    expected_outcome: issue.expected_outcome,
    acceptance_criteria: issue.acceptance_criteria,
  };
  return [
    'Implement the Tangent issue below in the current Git repository.',
    'Follow the repository instructions in AGENTS.md and make the smallest complete change that meets the acceptance criteria.',
    'Keep changes inside this repository. Do not commit, push, access credentials, or change Tangent issue state.',
    'Run relevant project checks and report what changed and which checks you ran.',
    '',
    'Tangent issue data:',
    JSON.stringify(task, null, 2),
    '',
  ].join('\n');
}

async function reportRunFailure(issueId: number, detail: string, client: TangentClient, streams: CliStreams): Promise<void> {
  try {
    await client.addComment(issueId, reportBody(`Codex did not complete issue #${issueId}.`, detail));
  } catch (error) {
    streams.stderr(`Could not post the Codex failure note: ${safeInline(errorMessage(error))}\n`);
  }
}

function reportBody(heading: string, output: string): string {
  const body = `${heading}\n\n${output.trim() || '(Codex returned no summary.)'}`;
  const characters = [...body];
  return characters.length <= 10_000
    ? body
    : `${characters.slice(0, 9_970).join('')}… (truncated)`;
}

function usageError(streams: CliStreams, message: string): number {
  streams.stderr(`${message}\n\n${USAGE}`);
  return 2;
}

function parsePositiveId(value: string | undefined): number | undefined {
  if (value === undefined || !/^\d+$/.test(value)) return undefined;
  const id = Number(value);
  return Number.isSafeInteger(id) && id > 0 ? id : undefined;
}

function formatProjects(projects: AgentProject[]): string {
  if (projects.length === 0) return 'No projects available to this agent.\n';
  return [
    'ID  STATUS  NAME',
    ...projects.map((project) => `${project.id}  ${safeInline(project.status)}  ${safeInline(project.name)}`),
    '',
  ].join('\n');
}

function formatIssues(issues: AgentIssue[]): string {
  if (issues.length === 0) return 'No open issues in this project.\n';
  return [
    'ID  STATUS  PRIORITY  TITLE',
    ...issues.map((issue) => `${issue.id}  ${safeInline(issue.status)}  ${safeInline(issue.priority)}  ${safeInline(issue.title)}`),
    '',
  ].join('\n');
}

function formatIssue(issue: AgentIssue): string {
  return [
    `Issue #${issue.id}: ${safeInline(issue.title)}`,
    `Project: ${issue.project_id}`,
    `Status: ${safeInline(issue.status)}  Priority: ${safeInline(issue.priority)}`,
    '',
    formatBlock('Description', issue.description),
    formatBlock('Context', issue.context),
    formatBlock('Expected outcome', issue.expected_outcome),
    formatBlock('Acceptance criteria', issue.acceptance_criteria),
    '',
  ].join('\n');
}

function formatBlock(label: string, value: string): string {
  const clean = safeMultiline(value).trim();
  return `${label}:\n${clean === '' ? '(empty)' : clean}`;
}

function safeInline(value: string): string {
  return safeMultiline(value).replace(/\s+/g, ' ').trim();
}

function safeMultiline(value: string): string {
  return value
    .replace(/\u001b\](?:[^\u0007]|\u001b(?!\\))*(?:\u0007|\u001b\\)/g, '')
    .replace(/\u001b\[[0-?]*[ -/]*[@-~]/g, '')
    .replace(/[\u0000-\u0008\u000b-\u001f\u007f-\u009f]/g, '');
}

function errorMessage(error: unknown): string {
  return error instanceof Error ? error.message : 'Unexpected error while contacting Tangent.';
}
