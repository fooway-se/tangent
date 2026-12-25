import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import {
  diffIssueCollections,
  nextIssuePollDelay,
  shouldDeferIssueUpdates,
} from '../../public/assets/issue-polling.js';

const app = await readFile(new URL('../../frontend/src/app.ts', import.meta.url), 'utf8');
const pollingController = await readFile(new URL('../../frontend/src/issue-polling-controller.ts', import.meta.url), 'utf8');
const issueBoardUi = await readFile(new URL('../../frontend/src/issue-board-ui.ts', import.meta.url), 'utf8');
const issueBoardView = await readFile(new URL('../../frontend/src/issue-board-view.ts', import.meta.url), 'utf8');
const html = await readFile(new URL('../../public/app.html', import.meta.url), 'utf8');
const apiSource = await readFile(new URL('../../frontend/src/api.ts', import.meta.url), 'utf8');
const domHelpers = await readFile(new URL('../../frontend/src/dom-helpers.ts', import.meta.url), 'utf8');

test('issue collection diff identifies only added, changed, and removed issues', () => {
  const before = [
    { id: 1, title: 'Same', status: 'todo' },
    { id: 2, title: 'Old title', status: 'backlog' },
    { id: 3, title: 'Removed', status: 'done' },
  ];
  const after = [
    { id: 1, title: 'Same', status: 'todo' },
    { id: 2, title: 'New title', status: 'doing' },
    { id: 4, title: 'Added', status: 'backlog' },
  ];

  assert.deepEqual(diffIssueCollections(before, after), {
    added: [4],
    changed: [2],
    removed: [3],
  });
});

test('issue navigation has no deleted issue list or restore route', () => {
  assert.doesNotMatch(app, /deletedProjectIssues|loadDeletedProjectIssues|showDeletedIssues|issues\/deleted|issues\/\$\{issue\.id\}\/restore/);
  assert.doesNotMatch(html, /deleted-issues-details|deleted-issue-list|id="issue-delete-recovery-note"/);
  assert.match(html, /id="issue-delete-confirm"[^>]*>Delete permanently<\/button>/);
  assert.match(html, /discussion, status history, and notifications will also be deleted\. This cannot be undone\./);
});

test('issue polling backs off when quiet, resets after changes, and slows in the background', () => {
  assert.equal(nextIssuePollDelay(1000, false, false), 1500);
  assert.equal(nextIssuePollDelay(9000, false, false), 10000);
  assert.equal(nextIssuePollDelay(9000, true, false), 1000);
  assert.equal(nextIssuePollDelay(1000, false, true), 5000);
  assert.equal(nextIssuePollDelay(9000, false, true), 10000);
});

test('issue updates wait while the user is editing issue controls', () => {
  assert.equal(shouldDeferIssueUpdates({ issueEditorOpen: true }), true);
  assert.equal(shouldDeferIssueUpdates({ quickAddActive: true }), true);
  assert.equal(shouldDeferIssueUpdates({ filterFocused: true }), true);
  assert.equal(shouldDeferIssueUpdates({ dialogOpen: true }), true);
  assert.equal(shouldDeferIssueUpdates({}), false);
});

test('issue polling is conditional and board rendering keeps unchanged issue rows', () => {
  assert.match(app, /fetchConditional\(fetch, `\$\{apiBaseUrl\}\/projects\/\$\{projectId\}\/issues`, etag\)/);
  assert.match(apiSource, /headers\.set\('If-None-Match', etag\)/);
  assert.match(pollingController, /fetchConditionalIssueList\(projectId, currentActiveEtag\)/);
  assert.doesNotMatch(pollingController, /deletedEtag|DeletedIssues/);
  assert.match(pollingController, /hasDeferredChanges/);
  assert.match(issueBoardUi, /rowRenderSignatures/);
  assert.match(pollingController, /const deferUpdates = deferUpdatesAtStart \|\| options\.issueUpdatesAreDeferred\(\)/);

  const renderer = issueBoardView;
  assert.match(renderer, /issueBoardUi\.render/);
  assert.doesNotMatch(renderer, /issueList\.replaceChildren\(/);
  assert.match(app, /import \{ placeNodeAtPosition \} from '\.\/dom-helpers\.js'/);
  assert.match(domHelpers, /function placeNodeAtPosition\(/);
  assert.doesNotMatch(app, /rows\.append\(row\)/);
  assert.doesNotMatch(app, /issueList\.append\(details\)/);
});
