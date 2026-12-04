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
    addComment: async () => ({ message: { id: 9 } }),
    updateStatus: async (_issueId, status) => ({ issue: { id: 42, status } }),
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

test('run confirms the local repo, starts Codex, posts its result, and moves the issue to testing', async () => {
  const result = output();
  const events = [];
  const client = fakeClient({
    getIssue: async (id) => {
      events.push(`get:${id}`);
      return { issue: {
        id: 42,
        project_id: 7,
        title: 'Fix export',
        description: 'CSV exports omit labels.',
        context: 'Labels must be preserved.',
        expected_outcome: 'The downloaded file includes labels.',
        acceptance_criteria: 'CSV contains a labels column.',
        status: 'todo',
        priority: 'high',
      } };
    },
    updateStatus: async (id, status) => {
      events.push(`status:${id}:${status}`);
      return { issue: { id, status } };
    },
    addComment: async (id, body) => {
      events.push(`comment:${id}`);
      assert.match(body, /Codex completed/);
      assert.match(body, /Added the labels column/);
      return { message: { id: 9 } };
    },
  });

  const code = await runCli(['run', '42'], client, result.streams, {
    workingDirectory: '/work/products/app',
    hasUncommittedChanges: true,
    confirm: async ({ issue, workingDirectory, hasUncommittedChanges }) => {
      events.push('confirm');
      assert.equal(issue.id, 42);
      assert.equal(workingDirectory, '/work/products/app');
      assert.equal(hasUncommittedChanges, true);
      return true;
    },
    runCodex: async (prompt, cwd) => {
      events.push('codex');
      assert.equal(cwd, '/work/products/app');
      assert.match(prompt, /acceptance_criteria/);
      assert.match(prompt, /CSV contains a labels column/);
      return { exitCode: 0, output: 'Added the labels column.' };
    },
  });

  assert.equal(code, 0, result.stderr.join(''));
  assert.deepEqual(events, [
    'get:42',
    'confirm',
    'status:42:doing',
    'codex',
    'comment:42',
    'status:42:testing',
  ]);
  assert.match(result.stdout.join(''), /Starting Codex/);
  assert.match(result.stdout.join(''), /testing/);
});

test('declining a run leaves Tangent and the local repo untouched', async () => {
  const result = output();
  const events = [];
  const client = fakeClient({
    getIssue: async () => ({ issue: { id: 42, project_id: 7, title: 'Fix export', status: 'todo' } }),
    updateStatus: async () => { events.push('status'); },
    addComment: async () => { events.push('comment'); },
  });

  const code = await runCli(['run', '42'], client, result.streams, {
    workingDirectory: '/work/app',
    hasUncommittedChanges: false,
    confirm: async () => false,
    runCodex: async () => { events.push('codex'); return { exitCode: 0, output: '' }; },
  });

  assert.equal(code, 0);
  assert.deepEqual(events, []);
  assert.match(result.stdout.join(''), /cancelled/i);
});

test('failed Codex runs remain doing and report their failure', async () => {
  const result = output();
  const events = [];
  const client = fakeClient({
    getIssue: async () => ({ issue: { id: 42, project_id: 7, title: 'Fix export', status: 'todo' } }),
    updateStatus: async (_id, status) => { events.push(`status:${status}`); },
    addComment: async (_id, body) => { events.push(`comment:${body}`); },
  });

  const code = await runCli(['run', '42'], client, result.streams, {
    workingDirectory: '/work/app',
    hasUncommittedChanges: false,
    confirm: async () => true,
    runCodex: async () => ({ exitCode: 2, output: 'Codex could not complete the task.' }),
  });

  assert.equal(code, 1);
  assert.deepEqual(events.map((event) => event.startsWith('comment:') ? 'comment' : event), [
    'status:doing',
    'comment',
  ]);
  assert.doesNotMatch(events.join('\n'), /status:testing/);
  assert.match(result.stderr.join(''), /exited with code 2/i);
});

test('closed issues cannot be run', async () => {
  const result = output();
  let confirmed = false;
  const client = fakeClient({
    getIssue: async () => ({ issue: { id: 42, project_id: 7, title: 'Closed', status: 'done' } }),
  });

  const code = await runCli(['run', '42'], client, result.streams, {
    workingDirectory: '/work/app',
    hasUncommittedChanges: false,
    confirm: async () => { confirmed = true; return true; },
    runCodex: async () => ({ exitCode: 0, output: '' }),
  });

  assert.equal(code, 2);
  assert.equal(confirmed, false);
  assert.match(result.stderr.join(''), /completed or cancelled/);
});
