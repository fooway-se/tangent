import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { initProjectStatsUi } from '../../public/assets/project-stats-ui.js';

const html = await readFile(new URL('../../public/app.html', import.meta.url), 'utf8');
const app = await readFile(new URL('../../frontend/src/app.ts', import.meta.url), 'utf8');
const styles = await readFile(new URL('../../public/assets/app.css', import.meta.url), 'utf8');

class FakeElement {
  constructor() {
    this.children = [];
    this.attributes = new Map();
    this.style = {};
    this.hidden = false;
    this._text = '';
  }

  append(...elements) { this.children.push(...elements); }
  replaceChildren(...elements) { this.children = [...elements]; this._text = ''; }
  setAttribute(name, value) { this.attributes.set(name, value); }
  removeAttribute(name) { this.attributes.delete(name); }
  set textContent(value) { this._text = String(value); this.children = []; }
  get textContent() { return this._text + this.children.map((child) => child.textContent).join(''); }
}

function withPage(t) {
  const previous = globalThis.document;
  const view = new FakeElement();
  const elements = new Map([
    ['#project-stats-status', new FakeElement()],
    ['#project-stats-summary', new FakeElement()],
    ['#project-stats-workload', new FakeElement()],
    ['#project-stats-completed', new FakeElement()],
  ]);
  view.querySelector = (selector) => elements.get(selector) ?? null;
  globalThis.document = { createElement: () => new FakeElement() };
  t.after(() => {
    if (previous === undefined) delete globalThis.document;
    else globalThis.document = previous;
  });
  return { view, elements };
}

test('project Stats tab opens a project-scoped stats panel beside Notes', () => {
  assert.match(html, /id="notes-tab"[\s\S]*id="stats-tab"/);
  assert.match(html, /id="stats-tab"[^>]*role="tab"[^>]*aria-controls="project-stats-view"[^>]*>Stats<\/button>/);
  assert.match(html, /id="project-stats-view"[^>]*role="tabpanel"[^>]*aria-labelledby="stats-tab"/);
  assert.match(app, /function switchProjectTab\(tab: 'issues' \| 'members' \| 'notes' \| 'stats'/);
  assert.match(app, /api<\{ stats: ProjectStats \}>\(`\/projects\/\$\{projectId\}\/stats`\)/);
});

test('project statistics render themed workload and an eight week completion chart', async (t) => {
  const { view, elements } = withPage(t);
  const project = { id: 7 };
  const calls = [];
  const stats = {
    summary: { total: 4, open: 3, done: 1, blocked: 1, overdue: 1 },
    workload: [{
      assignee_id: 8,
      assignee_name: 'Developer',
      backlog: 0,
      todo: 1,
      doing: 1,
      testing: 0,
      total: 2,
      blocked: 1,
      overdue: 1,
    }],
    completed_by_week: Array.from({ length: 8 }, (_, index) => ({
      week_start: `2026-11-${String(2 + index * 7).padStart(2, '0')}`,
      completed_count: index === 7 ? 1 : 0,
    })),
  };
  const ui = initProjectStatsUi({
    view,
    getProject: () => project,
    loadStats: async (projectId) => {
      calls.push(projectId);
      return stats;
    },
    onUnauthorized: () => assert.fail('session should remain signed in'),
  });

  await ui.load(project.id);

  assert.deepEqual(calls, [7]);
  assert.match(elements.get('#project-stats-summary').textContent, /Open3/);
  assert.match(elements.get('#project-stats-summary').textContent, /Blocked1/);
  assert.match(elements.get('#project-stats-workload').textContent, /Developer/);
  assert.match(elements.get('#project-stats-workload').textContent, /2 tasks/);
  assert.equal(elements.get('#project-stats-workload').children.length, 1);
  assert.equal(elements.get('#project-stats-completed').children.length, 8);
  assert.equal(elements.get('#project-stats-status').textContent, '');
  assert.equal(view.attributes.get('aria-busy'), 'false');
  assert.match(styles, /\.project-stats-segment\.is-doing\s*\{[^}]*var\(--accent\)/);
  assert.match(styles, /\.project-stats-segment\.is-testing\s*\{[^}]*var\(--success\)/);
  assert.match(styles, /\.project-stats-summary-item\.is-overdue[^}]*var\(--danger\)/);
  assert.doesNotMatch(styles, /\.project-stats-[^\n]*#[0-9a-f]{3,8}/i);

  ui.reset();
  assert.equal(elements.get('#project-stats-workload').children.length, 0);
  assert.equal(elements.get('#project-stats-completed').children.length, 0);
});
