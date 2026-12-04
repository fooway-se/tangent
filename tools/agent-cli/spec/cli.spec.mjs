import assert from 'node:assert/strict';
import test from 'node:test';
import { runCli } from '../dist/cli.js';

function output() {
  const stdout = [];
  const stderr = [];
  return {
    stdout,
    stderr,
    streams: {
      stdout: (value) => stdout.push(value),
      stderr: (value) => stderr.push(value),
    },
  };
}

function fakeClient(overrides = {}) {
  return {
    listProjects: async () => ({ projects: [{ id: 7, name: 'Docs refresh', status: 'active' }] }),
    listIssues: async () => ({ issues: [{ id: 12, title: 'Fix export', status: 'todo', priority: 'high' }] }),
    getIssue: async () => ({
      issue: {
        id: 42,
        project_id: 7,
        title: 'Fix export',
        description: 'CSV exports omit labels.',
        context: 'Labels must be preserved.',
        expected_outcome: 'The downloaded file includes labels.',
        acceptance_criteria: 'CSV contains a labels column.\nExisting exports remain valid.',
        status: 'todo',
        priority: 'high',
      },
    }),
    ...overrides,
  };
}

test('projects command lists only projects returned for the configured agent', async () => {
  const result = output();
  const code = await runCli(['projects'], fakeClient(), result.streams);

  assert.equal(code, 0);
  assert.match(result.stdout.join(''), /Docs refresh/);
  assert.match(result.stdout.join(''), /active/);
  assert.equal(result.stderr.length, 0);
});

test('issues command parses a project ID and displays issue summaries', async () => {
  const result = output();
  let requestedProjectId;
  const code = await runCli(['issues', '7'], fakeClient({
    listIssues: async (projectId) => {
      requestedProjectId = projectId;
      return { issues: [{ id: 12, title: 'Fix export', status: 'todo', priority: 'high' }] };
    },
  }), result.streams);

  assert.equal(code, 0);
  assert.equal(requestedProjectId, 7);
  assert.match(result.stdout.join(''), /Fix export/);
  assert.match(result.stdout.join(''), /todo/);
});

test('show command displays issue context and acceptance criteria', async () => {
  const result = output();
  const code = await runCli(['show', '42'], fakeClient(), result.streams);

  assert.equal(code, 0);
  const text = result.stdout.join('');
  assert.match(text, /CSV exports omit labels/);
  assert.match(text, /Labels must be preserved/);
  assert.match(text, /The downloaded file includes labels/);
  assert.match(text, /Existing exports remain valid/);
});

test('unknown commands and invalid IDs show usage without calling the API', async () => {
  const result = output();
  let requestCount = 0;
  const client = fakeClient({
    listProjects: async () => { requestCount += 1; return { projects: [] }; },
  });

  assert.equal(await runCli(['unknown'], client, result.streams), 2);
  assert.equal(await runCli(['issues', '0'], client, result.streams), 2);
  assert.equal(requestCount, 0);
  assert.match(result.stderr.join(''), /Usage:/);
});

test('terminal output strips control sequences from issue content', async () => {
  const result = output();
  const client = fakeClient({
    getIssue: async () => ({ issue: {
      id: 42,
      title: 'Safe\u001b[2J title',
      description: 'Description',
      context: '',
      expected_outcome: '',
      acceptance_criteria: '',
      status: 'todo',
      priority: 'high',
    } }),
  });

  await runCli(['show', '42'], client, result.streams);

  assert.doesNotMatch(result.stdout.join(''), /\u001b/);
  assert.match(result.stdout.join(''), /Safe title/);
});
