import assert from 'node:assert/strict';
import test from 'node:test';
import { createTangentClient } from '../dist/client.js';

const token = 'b'.repeat(64);

function jsonResponse(status, body) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
  };
}

test('client reads projects, issues, and details through the scoped agent API', async () => {
  const requests = [];
  const client = createTangentClient({
    baseUrl: 'https://tangent.example/workspace/',
    token,
    workspaceId: 23,
    fetchImpl: async (url, init) => {
      requests.push({ url: String(url), init });
      return jsonResponse(200, { projects: [], issues: [], issue: { id: 42 } });
    },
  });

  await client.listProjects();
  await client.listIssues(7);
  await client.getIssue(42);

  assert.deepEqual(requests.map(({ url, init }) => [url, init.method]), [
    ['https://tangent.example/workspace/api/v1/agent/projects', 'GET'],
    ['https://tangent.example/workspace/api/v1/agent/projects/7/issues', 'GET'],
    ['https://tangent.example/workspace/api/v1/agent/issues/42', 'GET'],
  ]);
  for (const { init } of requests) {
    assert.equal(init.headers.get('Authorization'), `Bearer ${token}`);
    assert.equal(init.headers.get('X-Tangent-Workspace'), '23');
    assert.equal(init.headers.get('Cookie'), null);
  }
});

test('client validates IDs before making requests', async () => {
  let requestCount = 0;
  const client = createTangentClient({
    baseUrl: 'https://tangent.example',
    token,
    fetchImpl: async () => {
      requestCount += 1;
      return jsonResponse(200, {});
    },
  });

  await assert.rejects(client.listIssues('../users'), /positive integer/);
  await assert.rejects(client.getIssue(0), /positive integer/);
  assert.equal(requestCount, 0);
});

test('API errors are readable and do not expose the bearer token', async () => {
  const client = createTangentClient({
    baseUrl: 'https://tangent.example',
    token,
    fetchImpl: async () => jsonResponse(403, {
      error: { code: 'forbidden', message: 'This agent cannot read the project.' },
    }),
  });

  await assert.rejects(client.getIssue(42), (error) => {
    assert.equal(error.status, 403);
    assert.match(error.message, /cannot read the project/);
    assert.doesNotMatch(error.message, new RegExp(token));
    return true;
  });
});
