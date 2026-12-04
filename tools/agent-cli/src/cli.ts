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
  '  tangent help',
  '',
].join('\n');

export async function runCli(args: string[], client: TangentClient, streams: CliStreams): Promise<number> {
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

  return usageError(streams, command === undefined ? 'Choose a command.' : 'Unknown command or invalid arguments.');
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
