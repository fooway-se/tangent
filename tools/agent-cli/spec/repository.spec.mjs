import assert from 'node:assert/strict';
import test from 'node:test';
import { resolveRepositoryContext } from '../bin/repository.mjs';

test('repository context resolves the Git root and reports local changes', () => {
  const calls = [];
  const context = resolveRepositoryContext({
    cwd: '/work/app/src',
    execFileSyncImpl: (command, args, options) => {
      calls.push({ command, args, options });
      return args[0] === 'rev-parse' ? '/work/app\n' : ' M src/file.ts\n';
    },
  });

  assert.deepEqual(context, { workingDirectory: '/work/app', hasUncommittedChanges: true });
  assert.deepEqual(calls.map(({ command, args, options }) => [command, args, options.cwd]), [
    ['git', ['rev-parse', '--show-toplevel'], '/work/app/src'],
    ['git', ['status', '--porcelain'], '/work/app'],
  ]);
});

test('repository context refuses to run outside a Git repository', () => {
  assert.throws(() => resolveRepositoryContext({
    cwd: '/tmp',
    execFileSyncImpl: () => { throw new Error('git failed'); },
  }), /inside a Git repository/);
});
