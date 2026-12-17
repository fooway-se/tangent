import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { initWorkspaceDeletionUi } from '../../public/assets/workspace-deletion-ui.js';

class Element extends EventTarget {
  value = '';
  hidden = false;
  disabled = false;
  children = [];
  textContent = '';
  open = false;

  showModal() { this.open = true; }
  close() { this.open = false; }
  focus() {}
  setAttribute() {}
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this.children = children; }
}

const destination = { id: 9, name: 'Destination workspace', slug: 'destination', role: 'admin' };

function setup(respond, preview = { workspaces: [destination], project_count: 0, pending_deletion_count: 0 }) {
  const elements = new Map();
  const doc = {
    querySelector(selector) {
      if (!elements.has(selector)) elements.set(selector, new Element());
      return elements.get(selector);
    },
    createElement: () => new Element(),
  };
  const calls = [];
  const deleted = [];
  const destinations = [];
  const restored = [];
  const reports = [];
  const workspace = { id: 8, name: 'Client workspace', slug: 'client', role: 'admin' };
  const pending = { ...workspace, purge_after: '2026-12-23T12:00:00Z' };
  const ui = initWorkspaceDeletionUi({
    doc,
    getWorkspace: () => workspace,
    request: async (path, init) => {
      calls.push({ path, init });
      if (path === '/projects/bulk-move') return preview;
      return respond(path, pending);
    },
    onDeleted: (value, destinationId) => {
      deleted.push(value);
      destinations.push(destinationId);
    },
    onRestored: (value) => restored.push(value),
    report: (message, isError) => reports.push({ message, isError }),
  });
  return { ui, element: doc.querySelector, calls, pending, workspace, deleted, destinations, restored, reports };
}

test('workspace settings explain the second admin workspace requirement before deletion', () => {
  const html = readFileSync(new URL('../../public/app.html', import.meta.url), 'utf8');
  const deletionPanel = html.slice(html.indexOf('<h2>Delete current workspace</h2>'), html.indexOf('id="delete-workspace-button"'));
  assert.match(deletionPanel, /You must also be an admin of another active workspace/);
});

test('delete requires the exact workspace name and submits it once', async () => {
  const { element, calls, pending, deleted } = setup((_path, workspace) => ({ workspace }));
  element('#delete-workspace-button').dispatchEvent(new Event('click'));
  await new Promise(setImmediate);
  const input = element('#delete-workspace-name');
  const confirm = element('#delete-workspace-confirm');
  const form = element('#delete-workspace-form');
  assert.equal(element('#delete-workspace-dialog').open, true);
  assert.equal(confirm.disabled, true);
  input.value = 'client workspace';
  input.dispatchEvent(new Event('input'));
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  assert.deepEqual(calls.map(({ path }) => path), ['/projects/bulk-move']);

  input.value = 'Client workspace';
  input.dispatchEvent(new Event('input'));
  assert.equal(confirm.disabled, false);
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  await new Promise(setImmediate);
  assert.equal(calls.length, 2);
  assert.equal(calls[1].path, '/workspaces/8');
  assert.equal(calls[1].init.method, 'DELETE');
  assert.deepEqual(JSON.parse(calls[1].init.body), { name: 'Client workspace' });
  assert.deepEqual(deleted, [pending]);
  assert.equal(element('#delete-workspace-dialog').open, false);
});

test('project rejection appears in the dialog and keeps it available for retry', async () => {
  const { element, deleted } = setup(() => { throw new Error('This workspace contains projects.'); });
  element('#delete-workspace-button').dispatchEvent(new Event('click'));
  await new Promise(setImmediate);
  const input = element('#delete-workspace-name');
  input.value = 'Client workspace';
  input.dispatchEvent(new Event('input'));
  element('#delete-workspace-form').dispatchEvent(new Event('submit', { cancelable: true }));
  await new Promise(setImmediate);
  assert.deepEqual(deleted, []);
  assert.equal(element('#delete-workspace-dialog').open, true);
  assert.equal(element('#delete-workspace-error').textContent, 'This workspace contains projects.');
  assert.equal(element('#delete-workspace-confirm').disabled, false);
});

test('delete dialog requires a destination and sends the move and deletion together', async () => {
  const { element, calls, pending, deleted, destinations } = setup((_path, workspace) => ({ workspace }), {
    workspaces: [destination], project_count: 2, pending_deletion_count: 0,
  });
  element('#delete-workspace-button').dispatchEvent(new Event('click'));
  await new Promise(setImmediate);
  const select = element('#delete-workspace-destination');
  const input = element('#delete-workspace-name');
  const confirm = element('#delete-workspace-confirm');
  const form = element('#delete-workspace-form');
  assert.equal(element('#delete-workspace-move-fields').hidden, false);
  assert.equal(select.children.at(-1).textContent, destination.name);
  assert.equal(confirm.textContent, 'Move projects and delete workspace');
  input.value = 'Client workspace';
  input.dispatchEvent(new Event('input'));
  assert.equal(confirm.disabled, true);

  select.value = '10';
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  assert.equal(calls.length, 1);
  select.value = String(destination.id);
  select.dispatchEvent(new Event('change'));
  assert.equal(confirm.disabled, false);
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  await new Promise(setImmediate);
  assert.equal(calls.length, 2);
  assert.equal(calls[1].path, '/workspaces/8');
  assert.equal(calls[1].init.method, 'DELETE');
  assert.deepEqual(JSON.parse(calls[1].init.body), { name: 'Client workspace', destination_workspace_id: destination.id });
  assert.deepEqual(deleted, [pending]);
  assert.deepEqual(destinations, [destination.id]);
});

test('pending project deletion disables the combined action and shows how to unblock it', async () => {
  const { element, calls } = setup(() => assert.fail('Deletion should be blocked'), {
    workspaces: [destination], project_count: 2, pending_deletion_count: 1,
  });
  element('#delete-workspace-button').dispatchEvent(new Event('click'));
  await new Promise(setImmediate);
  element('#delete-workspace-name').value = 'Client workspace';
  element('#delete-workspace-form').dispatchEvent(new Event('submit', { cancelable: true }));
  assert.equal(element('#delete-workspace-confirm').disabled, true);
  assert.match(element('#delete-workspace-project-status').textContent, /pending deletion/);
  assert.equal(calls.length, 1);
});

test('the recovery screen lists a deleted workspace and restores it', async () => {
  const { ui, element, calls, workspace, restored } = setup((path, pending) => (
    path === '/workspaces/deleted' ? { workspaces: [pending] } : { workspace: { id: 8, name: 'Client workspace', slug: 'client', role: 'admin' } }
  ));
  await ui.load();
  const list = element('#workspace-recovery-list');
  assert.equal(list.children.length, 1);
  list.children[0].children.at(-1).dispatchEvent(new Event('click'));
  await new Promise(setImmediate);
  assert.equal(calls[1].path, '/workspaces/8/restore');
  assert.equal(calls[1].init.method, 'POST');
  assert.deepEqual(restored, [workspace]);
});

test('eligible workspace recovery offers a separate action to bring recorded projects back', async () => {
  const { ui, element, calls, workspace, restored } = setup((path, pending) => (
    path === '/workspaces/deleted'
      ? { workspaces: [{ ...pending, project_recovery: { workspace_id: 9, workspace_name: 'Destination workspace', project_count: 2 } }] }
      : { workspace, moved_project_count: 2 }
  ));
  await ui.load();
  for (const selector of ['#workspace-recovery-list', '#deleted-workspaces-list']) {
    const row = element(selector).children[0];
    assert.ok(row.children.some((item) => item.textContent === 'Restore'));
    assert.ok(row.children.some((item) => item.textContent === 'Restore and move projects back'));
    assert.ok(row.children.some((item) => /2 projects.*Destination workspace/.test(item.textContent)));
  }
  const row = element('#workspace-recovery-list').children[0];
  row.children.find((item) => item.textContent === 'Restore and move projects back').dispatchEvent(new Event('click'));
  await new Promise(setImmediate);
  assert.equal(calls[1].path, '/workspaces/8/restore');
  assert.equal(calls[1].init.method, 'POST');
  assert.deepEqual(JSON.parse(calls[1].init.body), { move_projects_back: true });
  assert.deepEqual(restored, [workspace]);
});
