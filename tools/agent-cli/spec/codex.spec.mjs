import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { PassThrough } from 'node:stream';
import test from 'node:test';
import { spawnCodex } from '../bin/codex.mjs';

test('Codex runs with workspace-write in the selected repo and without Tangent secrets', async () => {
  const child = new EventEmitter();
  child.stdin = new PassThrough();
  child.stdout = new PassThrough();
  const promptChunks = [];
  child.stdin.on('data', (chunk) => promptChunks.push(String(chunk)));
  const writes = [];
  let command;
  let args;
  let options;

  const resultPromise = spawnCodex('Implement the task.', '/work/app', {
    env: {
      PATH: '/usr/bin',
      TANGENT_URL: 'https://tangent.example',
      TANGENT_AGENT_TOKEN: 'secret-token',
      TANGENT_WORKSPACE_ID: '23',
      OPENAI_API_KEY: 'codex-key',
    },
    stdout: { write: (value) => writes.push(String(value)) },
    spawnImpl: (program, argv, spawnOptions) => {
      command = program;
      args = argv;
      options = spawnOptions;
      queueMicrotask(() => {
        child.stdout.write('Codex finished.');
        child.stdout.end();
        child.emit('close', 0, null);
      });
      return child;
    },
  });

  const result = await resultPromise;

  assert.equal(command, 'codex');
  assert.deepEqual(args, ['exec', '--sandbox', 'workspace-write', '-']);
  assert.equal(options.cwd, '/work/app');
  assert.deepEqual(options.stdio, ['pipe', 'pipe', 'inherit']);
  assert.deepEqual(promptChunks, ['Implement the task.']);
  assert.equal(options.env.TANGENT_AGENT_TOKEN, undefined);
  assert.equal(options.env.TANGENT_URL, undefined);
  assert.equal(options.env.TANGENT_WORKSPACE_ID, undefined);
  assert.equal(options.env.OPENAI_API_KEY, 'codex-key');
  assert.equal(result.exitCode, 0);
  assert.equal(result.output, 'Codex finished.');
  assert.deepEqual(writes, ['Codex finished.']);
});

test('Codex startup errors are returned to the caller', async () => {
  const child = new EventEmitter();
  child.stdin = new PassThrough();
  child.stdout = new PassThrough();

  const run = spawnCodex('Implement the task.', '/work/app', {
    env: {},
    stdout: { write() {} },
    spawnImpl: () => {
      queueMicrotask(() => child.emit('error', new Error('codex not found')));
      return child;
    },
  });

  await assert.rejects(run, /codex not found/);
});
