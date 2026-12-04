#!/usr/bin/env node

import { configFromEnvironment } from '../dist/config.js';
import { createTangentClient } from '../dist/client.js';
import { runCli } from '../dist/cli.js';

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
    const exitCode = await runCli(args, createTangentClient(config), streams);
    process.exitCode = exitCode;
  } catch (error) {
    const message = error instanceof Error ? error.message : 'Invalid Tangent CLI configuration.';
    streams.stderr(`Configuration error: ${message}\n`);
    process.exitCode = 1;
  }
}

function emptyClient() {
  return {
    async listProjects() { return { projects: [] }; },
    async listIssues() { return { issues: [] }; },
    async getIssue() { return { issue: {} }; },
  };
}
