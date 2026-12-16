import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { initProjectMoveUi } from '../../public/assets/project-move-ui.js';

class Element extends EventTarget {
  value = '';
  textContent = '';
  disabled = false;
  open = false;
  children = [];

  showModal() { this.open = true; }
  close() { this.open = false; }
  focus() {}
  replaceChildren(...children) { this.children = children; }
}

test('project move offers server-authorized destinations and submits an explicit selection once', async () => {
  const elements = new Map();
  const doc = {
    querySelector(selector) {
      if (!elements.has(selector)) elements.set(selector, new Element());
      return elements.get(selector);
    },
    createElement: () => new Element(),
  };
  const project = { id: 8, name: 'Client project', workspace_id: 1 };
  const result = { ...project, workspace_id: 3 };
  const calls = [];
  const moved = [];
  initProjectMoveUi({
    doc, getProject: () => project, getRole: () => 'admin', getWorkspaceId: () => 1,
    report: () => {}, onMoved: (item) => moved.push(item),
    request: async (path, init) => {
      calls.push({ path, init });
      return path.endsWith('move-destinations')
        ? { workspaces: [{ id: 3, name: 'Destination' }] }
        : { project: result };
    },
  });
  const element = doc.querySelector;
  element('#move-project-button').dispatchEvent(new Event('click'));
  await new Promise(setImmediate);
  const select = element('#move-project-destination');
  const confirm = element('#move-project-confirm');
  const form = element('#move-project-form');
  assert.equal(calls[0].path, '/projects/8/move-destinations');
  assert.equal(select.children.at(-1).textContent, 'Destination');
  assert.equal(confirm.disabled, true);
  select.value = '2';
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  assert.equal(calls.length, 1);
  select.value = '3';
  select.dispatchEvent(new Event('change'));
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  await new Promise(setImmediate);
  assert.equal(calls.length, 2);
  assert.equal(calls[1].path, '/projects/8/move');
  assert.equal(calls[1].init.method, 'POST');
  assert.deepEqual(JSON.parse(calls[1].init.body), { workspace_id: 3 });
  assert.deepEqual(moved, [result]);
  assert.equal(element('#move-project-dialog').open, false);
});

test('Workspace Admin offers a bulk move and explains projects left pending deletion', async () => {
  const html = readFileSync(new URL('../../public/app.html', import.meta.url), 'utf8');
  assert.match(html, /id="workspace-admin-workspaces-panel"[\s\S]*?id="move-all-projects-button"/);
  const elements = new Map();
  const doc = {
    querySelector(selector) {
      if (!elements.has(selector)) elements.set(selector, new Element());
      return elements.get(selector);
    },
    createElement: () => new Element(),
  };
  const calls = [];
  const completedMoves = [];
  initProjectMoveUi({
    doc, getProject: () => null, getRole: () => 'admin', getWorkspaceId: () => 1,
    report: () => {}, onMoved: () => assert.fail('Bulk move must not open the project view'),
    bulk: {
      getWorkspace: () => ({ id: 1, name: 'Source workspace' }),
      onMoved: (result) => completedMoves.push(result),
    },
    request: async (path, init) => {
      calls.push({ path, init });
      return init?.method === 'POST'
        ? { moved_count: 2, pending_deletion_count: 1 }
        : { workspaces: [{ id: 3, name: 'Destination' }], project_count: 2, pending_deletion_count: 1 };
    },
  });
  const element = doc.querySelector;
  element('#move-all-projects-button').dispatchEvent(new Event('click'));
  await new Promise(setImmediate);
  assert.equal(calls[0].path, '/projects/bulk-move');
  assert.match(element('#move-project-status').textContent, /2 projects.*1 project.*pending deletion/);

  const select = element('#move-project-destination');
  select.value = '3';
  select.dispatchEvent(new Event('change'));
  element('#move-project-form').dispatchEvent(new Event('submit', { cancelable: true }));
  await new Promise(setImmediate);
  assert.equal(calls[1].path, '/projects/bulk-move');
  assert.equal(calls[1].init.method, 'POST');
  assert.deepEqual(JSON.parse(calls[1].init.body), { workspace_id: 3 });
  assert.deepEqual(completedMoves, [{ moved_count: 2, pending_deletion_count: 1 }]);
});
