import { execFileSync } from 'node:child_process';

export function resolveRepositoryContext({ cwd = process.cwd(), execFileSyncImpl = execFileSync } = {}) {
  try {
    const workingDirectory = execFileSyncImpl('git', ['rev-parse', '--show-toplevel'], {
      cwd,
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'ignore'],
    }).trim();
    if (workingDirectory === '') throw new Error('Git returned an empty repository path.');

    const changes = execFileSyncImpl('git', ['status', '--porcelain'], {
      cwd: workingDirectory,
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'ignore'],
    });
    return { workingDirectory, hasUncommittedChanges: changes.trim() !== '' };
  } catch {
    throw new Error('Run tangent run from inside a Git repository and make sure Git is installed.');
  }
}
