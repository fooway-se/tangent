import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const html = await readFile(new URL('../../public/app.html', import.meta.url), 'utf8');
const app = await readFile(new URL('../../frontend/src/app.ts', import.meta.url), 'utf8');
const issueDetailView = await readFile(new URL('../../frontend/src/issue-detail-view.ts', import.meta.url), 'utf8');
const quickIssueUi = await readFile(new URL('../../frontend/src/quick-issue-ui.ts', import.meta.url), 'utf8');
const issueRelatedUi = await readFile(new URL('../../frontend/src/issue-related-ui.ts', import.meta.url), 'utf8');
const issueDetailEditUi = await readFile(new URL('../../frontend/src/issue-detail-edit-ui.ts', import.meta.url), 'utf8');
const css = await readFile(new URL('../../public/assets/app.css', import.meta.url), 'utf8');

test('issue detail editor sits in the center pane beside project chat', () => {
  const projectMainStart = html.indexOf('class="project-main"');
  const issueDetailStart = html.indexOf('id="issue-detail-view"', projectMainStart);
  const chatStart = html.indexOf('id="project-chat-column"', projectMainStart);
  assert.notEqual(issueDetailStart, -1, 'issue detail view exists');
  assert.ok(issueDetailStart < chatStart, 'issue detail view precedes the right chat column');

  const detail = html.slice(issueDetailStart, chatStart);
  for (const id of [
    'issue-back-button',
    'issue-detail-title',
    'issue-detail-description',
    'issue-detail-priority',
    'issue-detail-due-date',
    'issue-detail-status',
    'issue-detail-edit-form',
    'issue-detail-title-input',
    'issue-detail-description-input',
    'issue-detail-priority-input',
    'issue-detail-due-date-input',
    'issue-source-link',
    'issue-status-history',
    'issue-status-history-list',
  ]) {
    assert.ok(detail.includes(`id="${id}"`), `${id} is present in the detail view`);
  }
});

test('issue edit form groups compact fields and keeps its layout responsive', () => {
  const formStart = html.indexOf('<form id="issue-detail-edit-form"');
  const formEnd = html.indexOf('</form>', formStart);
  const form = html.slice(formStart, formEnd);
  const metadataStart = form.indexOf('<div class="issue-detail-edit-metadata">');
  const metadataEnd = form.indexOf('<div class="issue-detail-edit-options"', metadataStart);
  const metadata = form.slice(metadataStart, metadataEnd);
  const optionsStart = form.indexOf('<div class="issue-detail-edit-options">');
  const optionsEnd = form.indexOf('</div>', optionsStart);
  const options = form.slice(optionsStart, optionsEnd);

  assert.ok(metadataStart >= 0, 'short metadata fields share a compact grid');
  for (const id of [
    'issue-detail-priority-input',
    'issue-detail-due-date-input',
    'issue-detail-type-input',
    'issue-detail-assignee-input',
    'issue-detail-milestone-input',
  ]) {
    assert.ok(metadata.includes(`id="${id}"`), `${id} is in the compact metadata grid`);
  }
  assert.ok(!metadata.includes('id="issue-detail-ongoing-input"'), 'ongoing work is in the options grid');
  assert.doesNotMatch(form, /<h[1-6][^>]*>\s*(?:Progress|Guest sharing)\s*<\/h[1-6]>/, 'option groups have no visible headings');
  const optionIds = [
    'issue-detail-ongoing-input',
    'issue-detail-shared-input',
    'issue-detail-blocked-input',
    'issue-detail-approval-input',
    'issue-detail-blocking-reason-input',
  ];
  const optionPositions = optionIds.map((id) => options.indexOf(`id="${id}"`));
  assert.ok(optionPositions.every((position) => position >= 0), 'all five options are in one grid');
  assert.deepEqual(optionPositions, [...optionPositions].sort((a, b) => a - b), 'options follow the requested row and column order');
  assert.match(css, /\.issue-detail-edit-form\s*\{[^}]*max-width:\s*720px/);
  assert.match(css, /\.issue-detail-edit-metadata\s*\{[^}]*grid-template-columns:\s*repeat\(3,\s*minmax\(0,\s*1fr\)\)/);
  assert.match(css, /@container workspace-screen \(max-width: 680px\)\s*\{[^}]*\.issue-detail-edit-metadata\s*\{[^}]*repeat\(2,\s*minmax\(0,\s*1fr\)\)/);
  assert.match(css, /\.issue-detail-edit-options\s*\{[^}]*display:\s*grid[^}]*grid-template-columns:\s*repeat\(2,\s*minmax\(0,\s*1fr\)\)/);
  assert.match(css, /\.issue-detail-edit-blocking-reason\s*\{[^}]*grid-column:\s*1/);
  assert.match(css, /@container workspace-screen \(max-width: 480px\)\s*\{[^}]*\.issue-detail-edit-metadata\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)/);
});

test('issue detail can save existing editable fields and jump to its source message', () => {
  assert.match(issueDetailEditUi, /api<\{ issue: Issue \}>\(`\/issues\/\$\{issue\.id\}`/);
  assert.match(issueDetailEditUi, /method:\s*'PATCH'/);
  assert.match(quickIssueUi, /source_message_id/);
  assert.match(app, /scrollIntoView/);
  assert.match(issueDetailEditUi, /priority:\s*priorityInput\.value/);
  assert.match(issueDetailEditUi, /due_date:\s*dueDateInput\.value === '' \? null : dueDateInput\.value/);
  assert.match(issueDetailView, /issueDetailPriority\.textContent = options\.issuePriorityLabel\(issue\.priority\)/);
  assert.match(issueDetailView, /issueDetailDueDate\.textContent = issue\.due_date === null/);
});

test('issue quick add exposes priority and due date syntax', () => {
  assert.match(html, /priority:high/);
  assert.match(html, /due:YYYY-MM-DD/);
  assert.match(quickIssueUi, /priority:\s*parsedIssue\.priority/);
  assert.match(quickIssueUi, /due_date:\s*parsedIssue\.dueDate/);
});

test('issue detail loads a compact status history with actor and time', () => {
  assert.match(html, /<details id="issue-status-history"/);
  assert.match(issueRelatedUi, /`\/issues\/\$\{issueId\}\/history`/);
  assert.match(issueRelatedUi, /transition\.actor_name/);
  assert.match(issueRelatedUi, /transition\.created_at/);
});

test('status history has a strong visible keyboard focus state', () => {
  assert.match(css, /\.issue-status-history > summary:focus-visible\s*\{[^}]*outline:\s*2px solid var\(--accent\)/);
  assert.match(css, /\.issue-status-history > summary:focus-visible\s*\{[^}]*background:\s*var\(--screen-control-top\)/);
  assert.match(css, /\.issue-status-history > summary:focus-visible\s*\{[^}]*box-shadow:\s*0 0 0 4px var\(--focus-ring\)/);
});
