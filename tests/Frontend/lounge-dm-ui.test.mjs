import assert from 'node:assert/strict';
import test from 'node:test';
import { initLoungeDmUi } from '../../public/assets/lounge-dm-ui.js';

class FakeElement extends EventTarget {
  constructor(tagName = 'div') {
    super();
    this.tagName = tagName;
    this.children = [];
    this.attributes = new Map();
    this.dataset = {};
    this.className = '';
    this.textContent = '';
    this.value = '';
    this.hidden = false;
    this.disabled = false;
    this.open = false;
    this.scrollTop = 0;
    this.scrollHeight = 0;
    this.classList = {
      add: (value) => { this.className = [...new Set([...this.className.split(' ').filter(Boolean), value])].join(' '); },
      remove: (value) => { this.className = this.className.split(' ').filter((item) => item !== value).join(' '); },
      toggle: (value, enabled) => enabled ? this.classList.add(value) : this.classList.remove(value),
    };
  }

  setAttribute(name, value) { this.attributes.set(name, String(value)); }
  getAttribute(name) { return this.attributes.get(name) ?? null; }
  removeAttribute(name) { this.attributes.delete(name); }
  append(...children) {
    for (const child of children) {
      child.parentElement = this;
      this.children.push(child);
    }
  }
  insertBefore(child, before) {
    if (before === null || !this.children.includes(before)) {
      this.append(child);
      return child;
    }
    child.parentElement = this;
    this.children.splice(this.children.indexOf(before), 0, child);
    return child;
  }
  replaceChildren(...children) {
    for (const child of this.children) child.parentElement = null;
    this.children = [];
    this.append(...children);
  }
  matches(selector) {
    const messageMatch = selector.match(/^\.chat-message\[data-message-id="(\d+)"\]$/);
    if (messageMatch !== null) return this.className.split(' ').includes('chat-message') && this.dataset.messageId === messageMatch[1];
    if (selector.startsWith('.')) return this.className.split(' ').includes(selector.slice(1));
    if (selector === 'button[data-user-id]') return this.tagName === 'button' && this.dataset.userId !== undefined;
    return this.tagName === selector;
  }
  closest(selector) {
    let current = this;
    while (current !== undefined && current !== null) {
      if (current.matches(selector)) return current;
      current = current.parentElement;
    }
    return null;
  }
  querySelector(selector) {
    for (const child of this.children) {
      if (child.matches(selector)) return child;
      const found = child.querySelector(selector);
      if (found !== null) return found;
    }
    return null;
  }
  querySelectorAll(selector) {
    const found = [];
    for (const child of this.children) {
      if (child.matches(selector)) found.push(child);
      found.push(...child.querySelectorAll(selector));
    }
    return found;
  }
  showModal() { this.open = true; }
  close() { this.open = false; }
  focus() {}
}

test('Lounge starts a one-to-one DM from the member picker and sends into its conversation', async (t) => {
  const previous = {
    Element: globalThis.Element,
    window: globalThis.window,
  };
  globalThis.Element = FakeElement;
  const timers = new Map();
  let nextTimerId = 0;
  globalThis.window = {
    setTimeout(callback, delay) {
      const id = ++nextTimerId;
      timers.set(id, { callback, delay });
      return id;
    },
    clearTimeout(id) { timers.delete(id); },
  };
  const doc = { createElement: (tagName) => new FakeElement(tagName) };
  t.after(() => {
    for (const [key, value] of Object.entries(previous)) {
      if (value === undefined) delete globalThis[key];
      else globalThis[key] = value;
    }
  });

  const links = new FakeElement('nav');
  const emptyState = new FakeElement('p');
  const newMessageButton = new FakeElement('button');
  const previewToggle = new FakeElement('input');
  previewToggle.checked = true;
  const dialog = new FakeElement('dialog');
  const memberFilter = new FakeElement('input');
  const memberList = new FakeElement('ul');
  const panel = new FakeElement('section');
  const requests = [];
  const fetchPaths = [];
  const preferences = new Map();
  let conversations = [];
  let currentUserId = 11;
  const message = {
    id: 3,
    channel_id: 9,
    parent_id: null,
    author_id: 11,
    author_name: 'Admin',
    body: 'Private note',
    created_at: '2026-11-30T09:00:00Z',
    reply_count: 0,
    first_reply_id: null,
  };
  let nextMessageId = 4;
  const postedMessages = [];
  const selectedMessages = [];
  const ui = initLoungeDmUi({
    links,
    emptyState,
    newMessageButton,
    previewToggle,
    dialog,
    memberFilter,
    memberList,
    panel,
    isVisible: () => true,
    isDocumentHidden: () => false,
    getUserId: () => currentUserId,
    submitFormOnEnter() {},
    avatarInitials: (name) => name.trim().split(/\s+/).slice(0, 2).map((part) => part[0] ?? '').join('').toUpperCase(),
    compactMessage: (body) => body.replace(/\s+/g, ' ').trim(),
    onSelected() {},
    selectMessage(id, focus) { selectedMessages.push({ id, focus }); },
    onUnauthorized() { assert.fail('unexpected unauthorized response'); },
    report(messageText) { assert.fail(messageText); },
    storage: {
      getItem(key) { return preferences.get(key) ?? null; },
      setItem(key, value) { preferences.set(key, value); },
    },
    request: async (path, init = {}) => {
      requests.push({ path, init });
      if (path === '/lounge/dms') return { conversations };
      if (path === '/lounge/members') {
        return { members: [
          { id: 11, name: 'Admin', email: 'admin@example.test' },
          { id: 12, name: 'Developer', email: 'developer@example.test' },
          { id: 13, name: 'Designer', email: 'designer@example.test' },
        ] };
      }
      if (path === '/lounge/dms/12/messages' && init.method === 'POST') {
        const input = JSON.parse(init.body);
        postedMessages.push(input);
        const sentMessage = postedMessages.length === 1 ? message : {
          id: nextMessageId++,
          channel_id: 9,
          parent_id: input.parent_id ?? null,
          author_id: 11,
          author_name: 'Admin',
          parent_author_name: input.parent_id === message.id ? message.author_name : null,
          parent_body: input.parent_id === message.id ? message.body : null,
          body: input.body,
          created_at: '2026-11-30T09:01:00Z',
          reply_count: 0,
          first_reply_id: null,
        };
        conversations = [{ user_id: 12, name: 'Developer', last_message: sentMessage.body, last_message_at: sentMessage.created_at }];
        return { message: sentMessage };
      }
      assert.fail(`unexpected request ${path}`);
    },
    fetcher: async (path) => {
      fetchPaths.push(path);
      return {
        status: 200,
        ok: true,
        headers: { get: (name) => name === 'ETag' ? '"dm-3"' : null },
        json: async () => ({ messages: [] }),
      };
    },
    doc,
  });

  const flush = async () => {
    await new Promise((resolve) => setImmediate(resolve));
    await new Promise((resolve) => setImmediate(resolve));
  };
  ui.load();
  await flush();
  assert.deepEqual(requests.map(({ path }) => path), ['/lounge/dms']);
  assert.equal(previewToggle.checked, true);

  newMessageButton.dispatchEvent(new Event('click'));
  await flush();
  assert.equal(dialog.open, true);
  assert.deepEqual(requests.map(({ path }) => path), ['/lounge/dms', '/lounge/members']);
  memberFilter.value = 'dev';
  memberFilter.dispatchEvent(new Event('input'));
  const developerButton = memberList.querySelector('button[data-user-id]');
  assert.equal(developerButton.textContent, 'Developer');
  assert.equal(memberList.querySelectorAll('button[data-user-id]').length, 1);
  developerButton.dispatchEvent(new Event('click'));
  await flush();

  assert.equal(dialog.open, false);
  assert.equal(panel.hidden, false);
  assert.equal(panel.querySelector('.chat-heading').textContent, 'Developer');
  assert.deepEqual(fetchPaths.map((path) => path.slice(path.lastIndexOf('/api/v1'))), ['/api/v1/lounge/dms/12/messages']);
  const form = panel.querySelector('form');
  const composer = form.querySelector('textarea');
  composer.value = 'Private note';
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  await flush();

  const sent = requests.find(({ init }) => init.method === 'POST');
  assert.deepEqual(sent, {
    path: '/lounge/dms/12/messages',
    init: { method: 'POST', body: JSON.stringify({ body: 'Private note' }) },
  });
  assert.equal(panel.querySelector('.chat-message-body').textContent, 'Private note');
  const rootMessage = panel.querySelector('.chat-message');
  assert.equal(rootMessage.getAttribute('aria-keyshortcuts'), 'j k ArrowUp ArrowDown Home End PageUp PageDown Enter r');
  rootMessage.dispatchEvent(new Event('focusin'));
  assert.deepEqual(selectedMessages, [{ id: 3, focus: false }]);
  const replyButton = rootMessage.querySelector('.chat-reply-button');
  assert.equal(replyButton.textContent, 'Reply');
  replyButton.dispatchEvent(new Event('click'));
  assert.equal(panel.querySelector('.chat-reply-hint').hidden, false);
  assert.equal(panel.querySelector('.chat-reply-hint').textContent, 'Replying to Admin: Private note');
  form.querySelector('.chat-composer-actions').querySelector('button').dispatchEvent(new Event('click'));
  assert.equal(panel.querySelector('.chat-reply-hint').hidden, true);
  replyButton.dispatchEvent(new Event('click'));
  assert.equal(panel.querySelector('.chat-reply-hint').hidden, false);
  composer.value = 'Follow-up';
  form.dispatchEvent(new Event('submit', { cancelable: true }));
  await flush();
  assert.deepEqual(postedMessages, [
    { body: 'Private note' },
    { body: 'Follow-up', parent_id: 3 },
  ]);
  assert.equal(panel.querySelector('.chat-reply-hint').hidden, true);
  assert.equal(panel.querySelectorAll('.chat-message').length, 2);
  assert.equal(panel.querySelector('.chat-reply-context').textContent, '↳ Admin: Private note');
  assert.equal(rootMessage.querySelector('.chat-message-reply-count').textContent, '1 reply');
  const conversationLink = links.querySelector('button[data-user-id]');
  assert.equal(conversationLink.className, 'chat-message lounge-dm-link');
  assert.equal(conversationLink.querySelector('.chat-message-avatar').textContent, 'D');
  assert.equal(conversationLink.querySelector('.chat-message-author').querySelector('strong').textContent, 'Developer');
  assert.equal(conversationLink.querySelector('.chat-message-time').dateTime, '2026-11-30T09:01:00Z');
  assert.equal(conversationLink.querySelector('.chat-message-body').textContent, 'Follow-up');
  assert.equal(conversationLink.querySelector('.chat-message-body').hidden, false);

  previewToggle.checked = false;
  previewToggle.dispatchEvent(new Event('change'));
  assert.equal(conversationLink.querySelector('.chat-message-body').hidden, true);
  assert.equal(preferences.get('tangent:lounge-dm-previews:11'), 'false');
  previewToggle.checked = true;
  previewToggle.dispatchEvent(new Event('change'));
  assert.equal(conversationLink.querySelector('.chat-message-body').hidden, false);
  assert.equal(preferences.get('tangent:lounge-dm-previews:11'), 'true');

  currentUserId = 12;
  ui.load();
  await flush();
  assert.equal(previewToggle.checked, true);
  previewToggle.checked = false;
  previewToggle.dispatchEvent(new Event('change'));
  assert.equal(preferences.get('tangent:lounge-dm-previews:11'), 'true');
  assert.equal(preferences.get('tangent:lounge-dm-previews:12'), 'false');
  ui.dispose();
  assert.equal(timers.size, 0);
});
