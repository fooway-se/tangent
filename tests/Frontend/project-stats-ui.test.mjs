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
const apiSource = await readFile(new URL('../../frontend/src/api.ts', import.meta.url), 'utf8');

test('project Stats tab opens a project-scoped stats panel beside Notes', () => {
  assert.match(html, /id="notes-tab"[\s\S]*id="stats-tab"/);
  assert.match(html, /id="stats-tab"[^>]*role="tab"[^>]*aria-controls="project-stats-view"[^>]*>Stats<\/button>/);
  assert.match(html, /id="project-stats-view"[^>]*role="tabpanel"[^>]*aria-labelledby="stats-tab"/);
  assert.match(app, /function switchProjectTab\(tab: 'issues' \| 'members' \| 'notes' \| 'stats'/);
  assert.match(app, /\/projects\/\$\{projectId\}\/stats/);
  assert.match(app, /fetchConditional\(fetch, `\$\{apiBaseUrl\}\/projects\/\$\{projectId\}\/stats`, etag\)/);
  assert.match(apiSource, /headers\.set\('If-None-Match', etag\)/);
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
    loadStats: async (projectId, etag) => {
      calls.push([projectId, etag]);
      return { stats, etag: 'stats-v1' };
    },
    onUnauthorized: () => assert.fail('session should remain signed in'),
  });

  await ui.load(project.id);

  assert.deepEqual(calls, [[7, null]]);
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

test('project stats refresh keeps the current view until changed stats arrive', async (t) => {
  const { view, elements } = withPage(t);
  const project = { id: 7 };
  const calls = [];
  const firstStats = {
    summary: { total: 4, open: 3, done: 1, blocked: 1, overdue: 1 },
    workload: [],
    completed_by_week: [],
  };
  const refreshedStats = {
    ...firstStats,
    summary: { ...firstStats.summary, total: 5, open: 4 },
  };
  let resolveRefresh;
  const ui = initProjectStatsUi({
    view,
    getProject: () => project,
    loadStats: (projectId, etag) => {
      calls.push([projectId, etag]);
      if (calls.length === 1) return Promise.resolve({ stats: firstStats, etag: 'stats-v1' });
      return new Promise((resolve) => { resolveRefresh = resolve; });
    },
    onUnauthorized: () => assert.fail('session should remain signed in'),
  });

  await ui.load(7);
  const previousSummary = elements.get('#project-stats-summary').children[0];
  const refresh = ui.load(7);

  assert.deepEqual(calls, [[7, null], [7, 'stats-v1']]);
  assert.equal(elements.get('#project-stats-summary').children[0], previousSummary);
  assert.equal(elements.get('#project-stats-status').textContent, '');
  assert.equal(view.attributes.get('aria-busy'), 'true');

  resolveRefresh({ stats: refreshedStats, etag: 'stats-v2' });
  await refresh;

  assert.notEqual(elements.get('#project-stats-summary').children[0], previousSummary);
  assert.match(elements.get('#project-stats-summary').textContent, /Open4/);
  assert.equal(elements.get('#project-stats-status').textContent, '');
  assert.equal(view.attributes.get('aria-busy'), 'false');
});

test('unchanged project stats refresh leaves the rendered view intact', async (t) => {
  const { view, elements } = withPage(t);
  const project = { id: 7 };
  const calls = [];
  const stats = {
    summary: { total: 1, open: 1, done: 0, blocked: 0, overdue: 0 },
    workload: [],
    completed_by_week: [],
  };
  const ui = initProjectStatsUi({
    view,
    getProject: () => project,
    loadStats: async (projectId, etag) => {
      calls.push([projectId, etag]);
      return calls.length === 1
        ? { stats, etag: 'stats-v1' }
        : { stats: null, etag: 'stats-v1' };
    },
    onUnauthorized: () => assert.fail('session should remain signed in'),
  });

  await ui.load(7);
  const previousSummary = elements.get('#project-stats-summary').children[0];
  await ui.load(7);

  assert.deepEqual(calls, [[7, null], [7, 'stats-v1']]);
  assert.equal(elements.get('#project-stats-summary').children[0], previousSummary);
  assert.equal(elements.get('#project-stats-status').textContent, '');
  assert.equal(view.attributes.get('aria-busy'), 'false');
});
