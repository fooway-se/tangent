import assert from 'node:assert/strict';
import test from 'node:test';
import { initQuickIssueUi } from '../../public/assets/quick-issue-ui.js';

function createHarness(overrides = {}) {
  const state = { active: false, focused: null, reports: [], created: [], loaded: [], deferredResumes: 0, scheduled: [], currentProjectId: 7 };
  const title = {
    value: '',
    validity: '',
    addEventListener() {},
    focus() { state.focused = 'title'; },
    setCustomValidity(value) { this.validity = value; },
    reportValidity() { state.reportedValidity = true; },
    setSelectionRange(start, end) { state.selection = [start, end]; },
  };
  const description = { value: '', addEventListener() {} };
  const type = { value: 'task' };
  const priority = { value: 'medium' };
  const dueDate = { value: '' };
  const assignee = { value: '' };
  const milestone = { value: '', disabled: false };
  const ongoing = { checked: false, addEventListener() {} };
  const shared = { checked: false, addEventListener() {} };
  const approval = { checked: false, disabled: true };
  const fields = { title, description, type, priority, dueDate, assignee, milestone, ongoing, shared, approval };
  const form = {
    handlers: {},
    addEventListener(name, callback) { this.handlers[name] = callback; },
    reset() {
      title.value = '';
      description.value = '';
      type.value = 'task';
      priority.value = 'medium';
      dueDate.value = '';
      assignee.value = '';
      milestone.value = '';
      ongoing.checked = false;
      shared.checked = false;
      approval.checked = false;
    },
    contains(node) { return Object.values(fields).includes(node); },
    classList: { toggle(_name, active) { state.active = active; } },
  };
  const cancelButton = { hidden: true, addEventListener() {} };
  const descriptionDetails = { open: false, addEventListener() {} };
  const issueTabButton = { focus() { state.focused = 'issues-tab'; } };
  const projectView = { contains(node) { return node?.insideProject === true; } };
  const projectChatColumn = { contains(node) { return node?.insideChat === true; } };
  const opener = {
    insideChat: true,
    isConnected: true,
    closest() { return null; },
    focus() { state.focused = 'chat-opener'; },
  };
  const members = [{ id: 8, name: 'Ari' }];
  const milestones = [{ id: 9, name: 'Launch' }];
  let activeElement = null;
  const elements = {
    form, title, description, type, priority, dueDate, assignee, milestone, ongoing, shared, approval,
    cancelButton, descriptionDetails, issueTabButton, projectView, projectChatColumn,
  };
  const ui = initQuickIssueUi({
    elements,
    getProjectId: () => state.currentProjectId,
    getMembers: () => members,
    getMilestones: () => milestones,
    createIssue: overrides.createIssue ?? (async (projectId, payload) => { state.created.push({ projectId, payload }); }),
    loadIssues: async (projectId) => { state.loaded.push(projectId); },
    report: (message, isError = false) => state.reports.push({ message, isError }),
    onOpen: () => { state.opened = (state.opened ?? 0) + 1; },
    resumeDeferred: () => { state.deferredResumes += 1; },
    isProjectViewVisible: () => true,
    getActiveElement: () => activeElement,
    schedule: (callback) => state.scheduled.push(callback),
    submitFormOnEnter() {},
  });
  return { ui, state, fields, form, elements, opener, issueTabButton, descriptionDetails, setActiveElement: (node) => { activeElement = node; } };
}

function formValues(values = {}) {
  const form = new FormData();
  for (const [key, value] of Object.entries(values)) form.set(key, value);
  return form;
}

test('chat quick-add owns the source link and submits edited fields with parsed metadata', async () => {
  const { ui, state, fields, opener } = createHarness();
  ui.beginFromChat({ id: 31, body: 'Review launch @Ari type:bug' }, 7, opener);
  fields.description.value = 'Observed failure';
  fields.shared.checked = true;
  fields.approval.checked = true;

  await ui.submit(formValues({
    title: fields.title.value,
    description: fields.description.value,
    type: fields.type.value,
    priority: fields.priority.value,
    assignee_id: '',
    milestone_id: '',
    due_date: '',
  }));

  assert.equal(state.created.length, 1);
  assert.deepEqual(state.created[0], {
    projectId: 7,
    payload: {
      title: 'Review launch',
      description: 'Observed failure',
      type: 'bug',
      priority: 'medium',
      due_date: null,
      assignee_id: 8,
      is_shared: true,
      approval_requested: true,
      source_message_id: 31,
    },
  });
  assert.deepEqual(state.loaded, [7]);
  assert.equal(ui.hasDraft(), false);
  assert.equal(state.focused, 'title');
});

test('chat entry refuses to replace an existing draft and reopens the same source draft', () => {
  const { ui, state, fields, opener } = createHarness();
  ui.beginFromChat({ id: 31, body: 'Original' }, 7, opener);
  fields.title.value = 'My edited draft';

  assert.equal(ui.beginFromChat({ id: 31, body: 'Original' }, 7, opener), true);
  assert.equal(fields.title.value, 'My edited draft');
  assert.equal(ui.beginFromChat({ id: 32, body: 'Other' }, 7, opener), false);
  assert.equal(fields.title.value, 'My edited draft');
  assert.equal(state.reports.at(-1).message, 'Finish or cancel the current issue draft first.');
});

test('cancel clears the draft and source, then returns focus to the valid chat opener', async () => {
  const { ui, state, fields, opener } = createHarness();
  ui.beginFromChat({ id: 31, body: 'Draft title' }, 7, opener);
  fields.description.value = 'Some notes';
  ui.cancel();

  assert.equal(fields.title.value, '');
  assert.equal(fields.description.value, '');
  assert.equal(ui.hasDraft(), false);
  assert.equal(state.active, false);
  assert.equal(state.focused, 'chat-opener');
  assert.equal(state.deferredResumes, 1);
  assert.equal(ui.shouldDismissOnEscape(), false);

  fields.title.value = 'A separate manual issue';
  await ui.submit(formValues({
    title: fields.title.value,
    description: '',
    type: 'task',
    priority: 'medium',
    assignee_id: '',
    milestone_id: '',
    due_date: '',
  }));
  assert.equal(Object.hasOwn(state.created[0].payload, 'source_message_id'), false);
});

test('cancel falls back to the issue tab when the remembered opener is hidden or detached', () => {
  const { ui, state, opener, issueTabButton } = createHarness();
  const detachedOpener = { ...opener, isConnected: false };
  ui.handleFocusIn(detachedOpener);
  ui.cancel();
  assert.equal(state.focused, 'issues-tab');
  assert.equal(issueTabButton.focus instanceof Function, true);
});

test('switching projects resets a chat-backed draft and clears its source', () => {
  const { ui, fields, state, opener } = createHarness();
  ui.beginFromChat({ id: 31, body: 'Draft title' }, 7, opener);
  fields.description.value = 'Some notes';
  ui.resetForProject(8);
  assert.equal(fields.title.value, '');
  assert.equal(fields.description.value, '');
  assert.equal(ui.hasDraft(), false);
  assert.equal(state.active, false);
});

test('focus changes activate the form and an empty abandoned form closes cleanly', () => {
  const { ui, state, setActiveElement, descriptionDetails } = createHarness();
  const opener = { insideProject: true, isConnected: true, closest() { return null; }, focus() { state.focused = 'opener'; } };
  ui.handleFocusIn(opener);
  assert.equal(state.active, true);
  descriptionDetails.open = true;
  setActiveElement(opener);
  ui.handleFocusOut(opener);
  state.scheduled.shift()();
  assert.equal(descriptionDetails.open, false);
  assert.equal(state.active, false);
});

test('blurring a form with a draft leaves Escape responsible for cancelling it', () => {
  const { ui, fields, opener } = createHarness();
  ui.beginFromChat({ id: 31, body: 'Draft title' }, 7, opener);
  fields.title.value = 'Edited title';
  ui.onTextInputBlur();
  assert.equal(ui.hasDraft(), true);
  assert.equal(ui.shouldDismissOnEscape(), true);
  ui.cancel();
  assert.equal(ui.shouldDismissOnEscape(), false);
});

test('failed submission keeps the draft and source link available for correction', async () => {
  const attempts = [];
  const { ui, fields, state, opener } = createHarness({
    createIssue: async (projectId, payload) => {
      attempts.push({ projectId, payload });
      throw new Error('Request failed');
    },
  });
  ui.beginFromChat({ id: 31, body: 'Draft title' }, 7, opener);
  await ui.submit(formValues({
    title: fields.title.value,
    description: '',
    type: 'task',
    priority: 'medium',
    assignee_id: '',
    milestone_id: '',
    due_date: '',
  }));

  assert.equal(fields.title.value, 'Draft title');
  assert.equal(attempts[0].payload.source_message_id, 31);
  assert.equal(ui.hasDraft(), true);
  assert.equal(state.focused, 'title');
  assert.deepEqual(state.reports.at(-1), { message: 'Request failed', isError: true });
});

test('a blank title reports validity and does not create an issue', async () => {
  const { ui, fields, state } = createHarness();
  fields.title.value = '   ';
  await ui.submit(formValues({ title: fields.title.value }));
  assert.equal(state.created.length, 0);
  assert.equal(fields.title.validity, 'Enter an issue title before the optional fields.');
  assert.equal(state.reportedValidity, true);
});


test('a completed request for the previous project does not clear a newer draft', async () => {
  let finishCreate;
  const { ui, fields, state, opener } = createHarness({
    createIssue: () => new Promise((resolve) => { finishCreate = resolve; }),
  });
  ui.beginFromChat({ id: 31, body: 'Old draft' }, 7, opener);
  const submission = ui.submit(formValues({
    title: fields.title.value,
    description: '',
    type: 'task',
    priority: 'medium',
    assignee_id: '',
    milestone_id: '',
    due_date: '',
  }));

  state.currentProjectId = 8;
  ui.resetForProject(8);
  ui.beginFromChat({ id: 32, body: 'New project draft' }, 8, opener);
  finishCreate();
  await submission;

  assert.equal(fields.title.value, 'New project draft');
  assert.equal(ui.hasDraft(), true);
  assert.deepEqual(state.loaded, [7]);
});
