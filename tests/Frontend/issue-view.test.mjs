import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const html = await readFile(new URL('../../public/app.html', import.meta.url), 'utf8');
const app = await readFile(new URL('../../frontend/src/app.ts', import.meta.url), 'utf8');
const issueBoardView = await readFile(new URL('../../frontend/src/issue-board-view.ts', import.meta.url), 'utf8');
const quickIssueUi = await readFile(new URL('../../frontend/src/quick-issue-ui.ts', import.meta.url), 'utf8');
const projectChatUi = await readFile(new URL('../../frontend/src/project-chat-ui.ts', import.meta.url), 'utf8');
const css = await readFile(new URL('../../public/assets/app.css', import.meta.url), 'utf8');

test('project view has a compact progress strip, quick-add, and real issue controls', () => {
  for (const id of ['issue-progress', 'issue-progress-label', 'issue-filter', 'issue-grouping', 'issue-order', 'issue-form']) {
    assert.ok(html.includes(`id="${id}"`), `${id} exists`);
  }
  assert.match(html, /<option value="status">Group: Status<\/option>/);
  assert.match(html, /<option value="milestone">Group: Milestone<\/option>/);
  assert.match(html, /Order: Updated/);
});

test('the issue board keeps chat in its separate right column', () => {
  const center = html.indexOf('class="project-main"');
  const chat = html.indexOf('id="project-chat-column"');
  assert.ok(center >= 0 && chat > center);
});

test('the issue grouping control switches between status and milestone groups', () => {
  assert.match(app, /issueGrouping\.addEventListener\('change', \(\) => \{\s*clearBulkMoveSelection\(\);\s*renderProjectIssueBoard\(\);\s*\}\)/);
  assert.match(issueBoardView, /if \(options\.grouping\(\) === 'milestone'\) \{\s*renderMilestoneIssueBoard\(visible\)/);
  assert.match(issueBoardView, /function renderMilestoneIssueBoard\(/);
});

test('quick add parses optional metadata tokens only when creating an issue', () => {
  assert.match(quickIssueUi, /parseQuickIssueInput\(/);
  assert.match(quickIssueUi, /parsedIssue\.title === ''/);
  assert.match(quickIssueUi, /elements\.title\.setCustomValidity/);
  assert.match(quickIssueUi, /title: parsedIssue\.title/);
  assert.match(quickIssueUi, /type: parsedIssue\.type \?\? values\.get\('type'\)/);
  assert.match(quickIssueUi, /parsedIssue\.assigneeId/);
  assert.match(quickIssueUi, /parsedIssue\.milestoneId/);
  const chatStart = projectChatUi.indexOf('function create(projectId: number)');
  const chatEnd = projectChatUi.indexOf('\n    section.append(heading, nextMessageList, form);', chatStart);
  assert.doesNotMatch(projectChatUi.slice(chatStart, chatEnd), /parseQuickIssueInput/);
});

test('quick add has a mouse cancel action and supports complete issue planning', () => {
  for (const id of [
    'issue-quick-add-cancel', 'issue-quick-add-milestone',
    'issue-quick-add-shared', 'issue-quick-add-approval',
  ]) {
    assert.ok(html.includes(`id="${id}"`), `${id} exists`);
  }
  assert.match(html, /id="issue-quick-add-cancel"[^>]*>Cancel/);
  assert.match(quickIssueUi, /elements\.cancelButton\.addEventListener\('click', cancel\)/);
  assert.match(quickIssueUi, /issueInput\.milestone_id =/);
  assert.match(quickIssueUi, /if \(elements\.shared\.checked\) issueInput\.is_shared = true/);
  assert.match(quickIssueUi, /issueInput\.approval_requested = true/);
  assert.match(css, /\.issue-quick-add-actions\s*\{[^}]*display:\s*flex/);
});

test('canceling quick add keeps focus inside the active project', () => {
  assert.match(quickIssueUi, /elements\.projectView\.contains\(target\)/);
  assert.match(quickIssueUi, /elements\.issueTabButton\.focus\(\)/);
});

test('quick-add controls appear only while the form is active and align as a group', () => {
  assert.match(quickIssueUi, /elements\.form\.classList\.toggle\('is-active', active\)/);
  assert.match(quickIssueUi, /setActive\(true\)/);
  assert.match(quickIssueUi, /setActive\(false\)/);
  assert.match(css, /\.issue-quick-add:not\(\.is-active\) \.issue-description-details,[\s\S]*?\.issue-quick-add:not\(\.is-active\) \.issue-quick-add-actions\s*\{\s*display:\s*none/);
  assert.match(css, /\.issue-quick-add-actions\s*\{[^}]*align-items:\s*center/);
});

test('Escape dismisses an active quick-add form before leaving the project', () => {
  const dismissHandler = app.slice(app.indexOf('function dismissCurrentView'), app.indexOf('function projectStatusIsReadOnly'));
  assert.match(dismissHandler, /quickIssueUi\.shouldDismissOnEscape\(\)/);
  assert.match(dismissHandler, /quickIssueUi\.cancel\(\)/);
});
