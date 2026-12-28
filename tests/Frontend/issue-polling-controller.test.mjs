import assert from 'node:assert/strict';
import test from 'node:test';
import { initIssuePollingController } from '../../public/assets/issue-polling-controller.js';

function issue(id, title, status = 'todo') {
  return { id, title, status };
}

function response(issues, etag) {
  return { issues, etag };
}

function createHarness(overrides = {}) {
  const state = {
    projectId: 1,
    pollingActive: true,
    documentHidden: false,
    updatesDeferred: false,
    issues: [issue(1, 'Before')],
    selectedIssue: null,
    detailVisible: false,
  };
  const calls = {
    fetch: [], renderBoard: 0, renderDetail: 0, statusHistory: [], removedDetail: 0,
    errors: [], unauthorized: 0, pullRequests: [],
  };
  const timers = new Map();
  let nextTimerId = 1;
  const queues = { active: [] };
  const options = {
    getProjectId: () => state.projectId,
    isPollingActive: (projectId) => state.pollingActive && state.projectId === projectId,
    isDocumentHidden: () => state.documentHidden,
    issueUpdatesAreDeferred: () => state.updatesDeferred,
    getIssues: () => state.issues,
    setIssues: (issues) => { state.issues = issues; },
    getSelectedIssue: () => state.selectedIssue,
    setSelectedIssue: (issue) => { state.selectedIssue = issue; },
    isIssueDetailVisible: () => state.detailVisible,
    onIssueRemovedFromDetail: () => { calls.removedDetail += 1; state.detailVisible = false; },
    fetchConditionalIssueList: async (projectId, etag) => {
      calls.fetch.push({ projectId, etag });
      const result = queues.active.shift();
      if (result instanceof Error) throw result;
      return result;
    },
    renderIssueDetail: () => { calls.renderDetail += 1; },
    loadStatusHistory: (issueId) => { calls.statusHistory.push(issueId); },
    loadPullRequests: (issueId) => { calls.pullRequests.push(issueId); },
    renderBoard: () => { calls.renderBoard += 1; },
    onError: (error) => { calls.errors.push(error); return false; },
    setTimeout: (callback, delay) => {
      const id = nextTimerId++;
      timers.set(id, { callback, delay });
      return id;
    },
    clearTimeout: (id) => { timers.delete(id); },
    ...overrides,
  };
  const controller = initIssuePollingController(options);
  return { controller, state, calls, timers, queues, options };
}

test('polling refreshes active issues and a changed selected issue', async () => {
  const harness = createHarness();
  harness.state.selectedIssue = issue(1, 'Before', 'todo');
  const updated = issue(1, 'After', 'doing');
  const added = issue(2, 'New');
  harness.queues.active.push(response([updated, added], 'active-v1'));

  await harness.controller.poll(1);

  assert.deepEqual(harness.calls.fetch, [{ projectId: 1, etag: null }]);
  assert.deepEqual(harness.state.issues, [updated, added]);
  assert.equal(harness.state.selectedIssue, updated);
  assert.equal(harness.calls.renderDetail, 1);
  assert.deepEqual(harness.calls.statusHistory, [1]);
  assert.equal(harness.calls.renderBoard, 1);
  assert.equal(harness.controller.getDelay(), 1000);
});

test('conditional responses reuse the last ETag without rerendering unchanged collections', async () => {
  const harness = createHarness();
  harness.controller.seedActiveEtag('active-v1');
  harness.queues.active.push(response(null, 'active-v2'));

  await harness.controller.poll(1);

  assert.deepEqual(harness.calls.fetch, [{ projectId: 1, etag: 'active-v1' }]);
  assert.equal(harness.state.issues[0].title, 'Before');
  assert.equal(harness.calls.renderBoard, 0);
  assert.equal(harness.controller.getDelay(), 1500);

  harness.queues.active.push(response(null, 'active-v3'));
  await harness.controller.poll(1);
  assert.equal(harness.calls.fetch[1].etag, 'active-v2');
});

test('polling refreshes linked pull-request data while issue detail is open', async () => {
  const harness = createHarness();
  harness.state.selectedIssue = issue(1, 'Before');
  harness.state.detailVisible = true;
  harness.queues.active.push(response(null, 'active-v1'));

  await harness.controller.poll(1);

  assert.deepEqual(harness.calls.pullRequests, [1]);
});

test('removing the selected issue returns from its detail to the issue list', async () => {
  const harness = createHarness();
  harness.state.selectedIssue = issue(1, 'Before');
  harness.state.detailVisible = true;
  harness.queues.active.push(response([], 'active-v2'));

  await harness.controller.poll(1);

  assert.equal(harness.state.selectedIssue, null);
  assert.equal(harness.calls.removedDetail, 1);
  assert.equal(harness.state.detailVisible, false);
  assert.equal(harness.calls.renderBoard, 1);
});

test('deferred changes are retained and force an unconditional refresh when editing ends', async () => {
  const harness = createHarness();
  harness.state.updatesDeferred = true;
  const incoming = issue(1, 'Incoming');
  harness.queues.active.push(response([incoming], 'etag-v1'));

  await harness.controller.poll(1);

  assert.equal(harness.state.issues[0].title, 'Before');
  assert.equal(harness.calls.renderBoard, 0);
  assert.equal(harness.controller.hasDeferredChanges(), true);
  harness.state.updatesDeferred = false;
  harness.controller.resumeDeferred();
  assert.deepEqual([...harness.timers.values()].map((timer) => timer.delay), [0]);

  harness.queues.active.push(response([incoming], 'etag-v2'));
  await harness.controller.poll(1);

  assert.equal(harness.calls.fetch[1].etag, null);
  assert.equal(harness.state.issues[0], incoming);
  assert.equal(harness.controller.hasDeferredChanges(), false);
  assert.equal(harness.calls.renderBoard, 1);
});

test('hidden document polls back off and schedule another check without fetching', async () => {
  const harness = createHarness();
  harness.state.documentHidden = true;

  await harness.controller.poll(1);

  assert.equal(harness.calls.fetch.length, 0);
  assert.equal(harness.controller.getDelay(), 5000);
  assert.deepEqual([...harness.timers.values()].map((timer) => timer.delay), [5000]);
});

test('pausing invalidates an in-flight response so it cannot overwrite current issues', async () => {
  const harness = createHarness();
  let resolveActive;
  harness.options.fetchConditionalIssueList = (projectId, etag) => {
    calls.fetch.push({ projectId, etag });
    return new Promise((resolve) => { resolveActive = resolve; });
  };
  const calls = harness.calls;
  const pending = harness.controller.poll(1);
  harness.controller.pause();
  resolveActive(response([issue(1, 'Stale')], 'stale'));

  await pending;

  assert.equal(harness.state.issues[0].title, 'Before');
  assert.equal(harness.calls.renderBoard, 0);
  assert.equal(harness.timers.size, 0);
});

test('unauthorized errors are delegated without scheduling a retry', async () => {
  let controller;
  const harness = createHarness({
    fetchConditionalIssueList: async () => { throw new Error('Unauthorized'); },
    onError: () => {
      harness.calls.unauthorized += 1;
      controller.stop();
      return true;
    },
  });
  controller = harness.controller;

  await controller.poll(1);

  assert.equal(harness.calls.unauthorized, 1);
  assert.equal(harness.calls.renderBoard, 0);
  assert.equal(harness.timers.size, 0);
});

function deferred() {
  let resolve;
  let reject;
  const promise = new Promise((resolvePromise, rejectPromise) => {
    resolve = resolvePromise;
    reject = rejectPromise;
  });
  return { promise, resolve, reject };
}

test('a late successful initial load cannot overwrite issues after reopening the same project', async () => {
  const firstRequest = deferred();
  const secondRequest = deferred();
  let requestNumber = 0;
  const harness = createHarness({
    fetchConditionalIssueList: (projectId, etag) => {
      harness.calls.fetch.push({ projectId, etag });
      requestNumber += 1;
      return requestNumber === 1 ? firstRequest.promise : secondRequest.promise;
    },
  });

  const firstLoad = harness.controller.load(1);
  harness.controller.stop();
  const reopenedLoad = harness.controller.load(1);
  secondRequest.resolve(response([issue(1, 'Reopened project')], 'reopened-v1'));
  await reopenedLoad;
  firstRequest.resolve(response([issue(1, 'Stale project response')], 'stale-v1'));
  await firstLoad;

  assert.equal(harness.state.issues[0].title, 'Reopened project');
  assert.equal(harness.controller.isLoading(1), false);
  assert.equal(harness.controller.hasLoadError(1), false);
  assert.equal(harness.calls.renderBoard, 3);
});

test('a late failed initial load cannot mark a reopened project as failed', async () => {
  const firstRequest = deferred();
  const secondRequest = deferred();
  let requestNumber = 0;
  const harness = createHarness({
    fetchConditionalIssueList: (projectId, etag) => {
      harness.calls.fetch.push({ projectId, etag });
      requestNumber += 1;
      return requestNumber === 1 ? firstRequest.promise : secondRequest.promise;
    },
  });

  const firstLoad = harness.controller.load(1);
  harness.controller.stop();
  const reopenedLoad = harness.controller.load(1);
  secondRequest.resolve(response([issue(1, 'Reopened project')], 'reopened-v1'));
  await reopenedLoad;
  firstRequest.reject(new Error('Stale request failed'));
  await firstLoad;

  assert.equal(harness.state.issues[0].title, 'Reopened project');
  assert.equal(harness.controller.hasLoadError(1), false);
  assert.deepEqual(harness.calls.errors, []);
});


test('a late failed live refresh is ignored after reopening the same project', async () => {
  const refreshRequest = deferred();
  let requestNumber = 0;
  const harness = createHarness({
    fetchConditionalIssueList: (projectId, etag) => {
      harness.calls.fetch.push({ projectId, etag });
      requestNumber += 1;
      if (requestNumber === 1) return refreshRequest.promise;
      return Promise.resolve(response([issue(1, 'Reopened project')], 'reopened-v1'));
    },
  });
  const refresh = harness.controller.poll(1);
  harness.controller.stop();
  harness.queues.active.push(response([issue(1, 'Reopened project')], 'reopened-v1'));
  await harness.controller.load(1);
  refreshRequest.reject(new Error('Stale refresh failed'));
  await refresh;

  assert.equal(harness.state.issues[0].title, 'Reopened project');
  assert.deepEqual(harness.calls.errors, []);
  assert.equal(harness.controller.hasLoadError(1), false);
});

test('pausing live polling for SSE does not discard an initial issue load', async () => {
  const initialRequest = deferred();
  const harness = createHarness({
    fetchConditionalIssueList: () => initialRequest.promise,
  });
  const loading = harness.controller.load(1);
  harness.controller.pause();
  initialRequest.resolve(response([issue(1, 'Initial load')], 'initial-v1'));

  await loading;

  assert.equal(harness.state.issues[0].title, 'Initial load');
  assert.equal(harness.controller.isLoading(1), false);
});
