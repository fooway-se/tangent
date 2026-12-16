import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { initProjectDeletionUi } from '../../public/assets/project-deletion-ui.js';

class Element extends EventTarget {
  value = '';
  textContent = '';
  disabled = false;
  hidden = false;
  open = false;
  children = [];

  showModal() { this.open = true; }
  close() { this.open = false; }
  focus() {}
  setAttribute() {}
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this.children = children; }
}

test('delete and recovery controls are present in the project editor and project list', () => {
  const html = readFileSync(new URL('../../public/app.html', import.meta.url), 'utf8');
  assert.match(html, /id="project-edit-dialog"[\s\S]*?id="delete-project-button"[\s\S]*?<\/dialog>/);
  assert.match(html, /id="projects-view"[\s\S]*?id="deleted-projects-list"/);
  assert.match(html, /id="delete-project-dialog"[\s\S]*?seven days/);
});

test('project deletion requires the exact name and the recovery list can restore it', async () => {
  const elements = new Map();
  const doc = {
    querySelector(selector) {
      if (!elements.has(selector)) elements.set(selector, new Element());
      return elements.get(selector);
    },
    createElement: () => new Element(),
  };
  const project = { id: 8, name: 'Client project' };
  const pending = { ...project, purge_after: '2026-12-23T12:00:00Z' };
  const calls = [];
  const deleted = [];
  const restored = [];
  const ui = initProjectDeletionUi({
    doc, getProject: () => project, getRole: () => 'admin', getWorkspaceId: () => 1,
    report: () => {}, onDeleted: (value) => deleted.push(value), onRestored: (value) => restored.push(value),
    request: async (path, init) => {
      calls.push({ path, init });
      return path === '/projects/deleted' ? { projects: [pending] } : { project };
    },
  });
  const element = doc.querySelector;
  element('#delete-project-button').dispatchEvent(new Event('click'));
  const input = element('#delete-project-name');
  const form = element('#delete-project-form');
  input.value = 'client project';
  input.dispatchEvent(new Event('input'));
  assert.equal(element('#delete-project-confirm').disabled, true);
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  assert.equal(calls.length, 0);

  input.value = project.name;
  input.dispatchEvent(new Event('input'));
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  await new Promise(setImmediate);
  assert.equal(calls.length, 1);
  assert.equal(calls[0].path, '/projects/8');
  assert.equal(calls[0].init.method, 'DELETE');
  assert.deepEqual(JSON.parse(calls[0].init.body), { name: project.name });
  assert.deepEqual(deleted, [project]);
  assert.equal(element('#delete-project-dialog').open, false);

  await ui.load();
  const list = element('#deleted-projects-list');
  list.children[0].children.at(-1).dispatchEvent(new Event('click'));
  await new Promise(setImmediate);
  assert.equal(calls[2].path, '/projects/8/restore');
  assert.equal(calls[2].init.method, 'POST');
  assert.deepEqual(restored, [project]);
});
