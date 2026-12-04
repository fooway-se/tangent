#!/usr/bin/env node

import { createInterface } from 'node:readline/promises';
import { configFromEnvironment } from '../dist/config.js';
import { createTangentClient } from '../dist/client.js';
import { runCli } from '../dist/cli.js';
import { spawnCodex } from './codex.mjs';
import { resolveRepositoryContext } from './repository.mjs';

const args = process.argv.slice(2);
const streams = {
  stdout: (text) => process.stdout.write(text),
  stderr: (text) => process.stderr.write(text),
};

if (args.length === 0 || args[0] === 'help' || args[0] === '--help' || args[0] === '-h') {
  process.exitCode = await runCli(args, emptyClient(), streams);
} else {
  try {
    const config = configFromEnvironment(process.env);
    const client = createTangentClient(config);
    const runOptions = isValidRunCommand(args) ? {
      ...resolveRepositoryContext(),
      confirm: confirmRun,
      runCodex: spawnCodex,
    } : undefined;
    process.exitCode = await runCli(args, client, streams, runOptions);
  } catch (error) {
    const message = error instanceof Error ? error.message : 'Invalid Tangent CLI configuration.';
    streams.stderr(`Could not start: ${message}\n`);
    process.exitCode = 1;
  }
}

function isValidRunCommand(commandArgs) {
  if (commandArgs[0] !== 'run' || commandArgs.length !== 2 || !/^\d+$/.test(commandArgs[1])) return false;
  const issueId = Number(commandArgs[1]);
  return Number.isSafeInteger(issueId) && issueId > 0;
}

async function confirmRun({ issue, workingDirectory, hasUncommittedChanges }) {
  process.stderr.write(`\nTangent issue #${issue.id} in project ${issue.project_id}\n`);
  process.stderr.write(`Title: ${JSON.stringify(issue.title)}\n`);
  process.stderr.write(`Repository: ${JSON.stringify(workingDirectory)}\n`);
  if (hasUncommittedChanges) {
    process.stderr.write('Warning: this repository has uncommitted changes; Codex will work alongside them.\n');
  }

  const terminal = createInterface({ input: process.stdin, output: process.stderr });
  try {
    const answer = await terminal.question('Start Codex in this repository? [y/N] ');
    return /^y(es)?$/i.test(answer.trim());
  } finally {
    terminal.close();
  }
}

function emptyClient() {
  return {
    async listProjects() { return { projects: [] }; },
    async listIssues() { return { issues: [] }; },
    async getIssue() { return { issue: {} }; },
    async addComment() { return { message: {} }; },
    async updateStatus() { return { issue: {} }; },
  };
}
