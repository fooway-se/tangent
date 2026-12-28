import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const app = await readFile(new URL('../../frontend/src/app.ts', import.meta.url), 'utf8');
const projectChatUi = await readFile(new URL('../../frontend/src/project-chat-ui.ts', import.meta.url), 'utf8');
const quickIssueUi = await readFile(new URL('../../frontend/src/quick-issue-ui.ts', import.meta.url), 'utf8');

test('project chat delegates Create issue to the quick-add owner', () => {
  assert.match(projectChatUi, /options\.onCreateIssue\(message, createIssue, activeId\)/);
  assert.match(app, /onCreateIssue: \(message, trigger\) => beginCreateIssueFromChatMessage\(message, trigger\)/);
  assert.match(app, /quickIssueUi\.beginFromChat\(message, projectId, trigger\)/);
  assert.match(quickIssueUi, /sourceMessageId = message\.id/);
  assert.doesNotMatch(projectChatUi, /api<.*>\(`\/messages/);
});
