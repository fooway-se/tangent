import assert from 'node:assert/strict';
import test from 'node:test';
import { configFromEnvironment } from '../dist/config.js';

const token = 'a'.repeat(64);

test('configuration reads Tangent URL, token, and an optional workspace ID', () => {
  assert.deepEqual(configFromEnvironment({
    TANGENT_URL: 'https://tangent.example/install/',
    TANGENT_AGENT_TOKEN: token,
    TANGENT_WORKSPACE_ID: '23',
  }), {
    baseUrl: 'https://tangent.example/install/',
    token,
    workspaceId: 23,
  });
});

test('configuration requires a URL and a valid agent token', () => {
  assert.throws(() => configFromEnvironment({ TANGENT_AGENT_TOKEN: token }), /TANGENT_URL/);
  assert.throws(() => configFromEnvironment({ TANGENT_URL: 'https://tangent.example' }), /TANGENT_AGENT_TOKEN/);
  assert.throws(() => configFromEnvironment({
    TANGENT_URL: 'https://tangent.example',
    TANGENT_AGENT_TOKEN: 'short',
  }), /64-character lowercase hexadecimal/);
});

test('configuration validates URL safety and workspace IDs', () => {
  assert.throws(() => configFromEnvironment({
    TANGENT_URL: 'http://tangent.example',
    TANGENT_AGENT_TOKEN: token,
  }), /HTTPS except for localhost/);
  assert.equal(configFromEnvironment({
    TANGENT_URL: 'http://localhost:8081',
    TANGENT_AGENT_TOKEN: token,
  }).baseUrl, 'http://localhost:8081');
  assert.throws(() => configFromEnvironment({
    TANGENT_URL: 'https://user:pass@tangent.example',
    TANGENT_AGENT_TOKEN: token,
  }), /credentials/);
  assert.throws(() => configFromEnvironment({
    TANGENT_URL: 'https://tangent.example?token=secret',
    TANGENT_AGENT_TOKEN: token,
  }), /query or fragment/);
  assert.throws(() => configFromEnvironment({
    TANGENT_URL: 'https://tangent.example',
    TANGENT_AGENT_TOKEN: token,
    TANGENT_WORKSPACE_ID: '0',
  }), /positive integer/);
});
