import { spawn } from 'node:child_process';

const MAX_CAPTURED_OUTPUT_LENGTH = 200_000;

export function spawnCodex(prompt, workingDirectory, options = {}) {
  const spawnImpl = options.spawnImpl ?? spawn;
  const environment = options.env ?? process.env;
  const stdout = options.stdout ?? process.stdout;
  const childEnvironment = Object.fromEntries(
    Object.entries(environment).filter(([name]) => !name.startsWith('TANGENT_')),
  );

  return new Promise((resolve, reject) => {
    const child = spawnImpl('codex', [
      'exec',
      '--sandbox',
      'workspace-write',
      '-',
    ], {
      cwd: workingDirectory,
      env: childEnvironment,
      stdio: ['pipe', 'pipe', 'inherit'],
    });

    let output = '';
    let settled = false;
    child.stdout.setEncoding('utf8');
    child.stdout.on('data', (chunk) => {
      const text = String(chunk);
      output = `${output}${text}`.slice(-MAX_CAPTURED_OUTPUT_LENGTH);
      stdout.write(text);
    });
    child.stdin.end(prompt, 'utf8');
    child.once('error', (error) => {
      if (settled) return;
      settled = true;
      reject(error);
    });
    child.once('close', (code) => {
      if (settled) return;
      settled = true;
      resolve({ exitCode: Number.isInteger(code) ? code : 1, output });
    });
  });
}
