import { ApiFailure, api, apiBaseUrl } from './api-c96a28d6bb6c.js';
import { formatChatTimestamp } from './chat-time-257fc92db8bc.js';
const POLL_INTERVAL_MS = 5_000;
export function initLoungeDmUi(options) {
    const doc = options.doc ?? document;
    const request = options.request ?? api;
    const fetcher = options.fetcher ?? fetch;
    const listeners = new AbortController();
    let active = false;
    let recipient = null;
    let messageList = null;
    let composer = null;
    let sendButton = null;
    let panelListeners = null;
    let pollTimer = null;
    let etag = null;
    let latestMessageId = 0;
    let followLatest = true;
    let showMessagePreviews = true;
    let members = [];
    const messages = new Map();
    function storage() {
        if (options.storage !== undefined)
            return options.storage;
        try {
            return window.localStorage;
        }
        catch {
            return null;
        }
    }
    function previewPreferenceKey() {
        const userId = options.getUserId();
        return userId === null ? null : `tangent:lounge-dm-previews:${userId}`;
    }
    function readPreviewPreference() {
        const key = previewPreferenceKey();
        if (key === null)
            return true;
        try {
            return storage()?.getItem(key) !== 'false';
        }
        catch {
            return true;
        }
    }
    function updatePreviewVisibility() {
        for (const preview of options.links.querySelectorAll('.chat-message-body')) {
            preview.hidden = !showMessagePreviews;
        }
    }
    function setPreviewPreference(show) {
        showMessagePreviews = show;
        options.previewToggle.checked = show;
        updatePreviewVisibility();
        const key = previewPreferenceKey();
        if (key === null)
            return;
        try {
            storage()?.setItem(key, String(show));
        }
        catch {
            // A missing or full preference store should not affect the message list.
        }
    }
    function loadPreviewPreference() {
        showMessagePreviews = readPreviewPreference();
        options.previewToggle.checked = showMessagePreviews;
        updatePreviewVisibility();
    }
    function stopPolling() {
        if (pollTimer !== null)
            window.clearTimeout(pollTimer);
        pollTimer = null;
    }
    function selectConversationLink(userId) {
        for (const link of options.links.querySelectorAll('button[data-user-id]')) {
            if (Number(link.dataset.userId) === userId)
                link.setAttribute('aria-current', 'page');
            else
                link.removeAttribute('aria-current');
        }
    }
    function renderConversations(conversations) {
        options.links.replaceChildren();
        options.emptyState.hidden = conversations.length > 0;
        if (conversations.length === 0) {
            options.links.append(options.emptyState);
            return;
        }
        for (const conversation of conversations) {
            const button = doc.createElement('button');
            button.className = 'chat-message lounge-dm-link';
            button.type = 'button';
            button.dataset.userId = String(conversation.user_id);
            const heading = doc.createElement('div');
            heading.className = 'chat-message-heading';
            const avatar = doc.createElement('span');
            avatar.className = 'chat-message-avatar';
            avatar.setAttribute('aria-hidden', 'true');
            avatar.textContent = options.avatarInitials(conversation.name);
            const authorDetails = doc.createElement('span');
            authorDetails.className = 'chat-message-author';
            const author = doc.createElement('strong');
            author.textContent = conversation.name;
            const time = doc.createElement('time');
            time.className = 'chat-message-time';
            time.dateTime = conversation.last_message_at;
            time.textContent = formatChatTimestamp(conversation.last_message_at);
            authorDetails.append(author, time);
            heading.append(avatar, authorDetails);
            const preview = doc.createElement('p');
            preview.className = 'chat-message-body';
            preview.textContent = options.compactMessage(conversation.last_message);
            preview.hidden = !showMessagePreviews;
            button.append(heading, preview);
            if (recipient?.id === conversation.user_id)
                button.setAttribute('aria-current', 'page');
            button.addEventListener('click', () => {
                renderConversation({ id: conversation.user_id, name: conversation.name, email: '' });
            });
            options.links.append(button);
        }
    }
    async function loadConversations() {
        try {
            const result = await request('/lounge/dms');
            if (!active)
                return;
            renderConversations(result.conversations);
        }
        catch (error) {
            if (!active)
                return;
            if (error instanceof ApiFailure && error.status === 401) {
                options.onUnauthorized();
                return;
            }
            options.report(error instanceof Error ? error.message : 'Could not load direct messages.', true);
        }
    }
    function renderMembers() {
        options.memberList.replaceChildren();
        const currentUserId = options.getUserId();
        const query = options.memberFilter.value.trim().toLocaleLowerCase();
        const available = members.filter((member) => member.id !== currentUserId
            && member.name.toLocaleLowerCase().includes(query));
        if (available.length === 0) {
            const empty = doc.createElement('li');
            empty.textContent = query === '' ? 'No teammates available.' : 'No teammates found.';
            options.memberList.append(empty);
            return;
        }
        for (const member of available) {
            const row = doc.createElement('li');
            const button = doc.createElement('button');
            button.className = 'lounge-dm-member';
            button.type = 'button';
            button.dataset.userId = String(member.id);
            button.textContent = member.name;
            button.addEventListener('click', () => {
                options.dialog.close();
                renderConversation(member);
            }, { signal: listeners.signal });
            row.append(button);
            options.memberList.append(row);
        }
    }
    async function openMemberPicker() {
        options.memberFilter.value = '';
        options.memberList.replaceChildren();
        const loading = doc.createElement('li');
        loading.textContent = 'Loading teammates…';
        options.memberList.append(loading);
        try {
            const result = await request('/lounge/members');
            if (!active)
                return;
            members = result.members;
            renderMembers();
            options.dialog.showModal();
            options.memberFilter.focus();
        }
        catch (error) {
            if (error instanceof ApiFailure && error.status === 401) {
                options.onUnauthorized();
                return;
            }
            options.report(error instanceof Error ? error.message : 'Could not load Lounge members.', true);
        }
    }
    function appendMessage(message) {
        if (messageList === null || messages.has(message.id))
            return;
        messages.set(message.id, message);
        latestMessageId = Math.max(latestMessageId, message.id);
        const item = doc.createElement('article');
        item.className = 'chat-message';
        item.dataset.messageId = String(message.id);
        const heading = doc.createElement('div');
        heading.className = 'chat-message-heading';
        const author = doc.createElement('strong');
        author.className = 'chat-message-author';
        author.textContent = message.author_name;
        const time = doc.createElement('time');
        time.className = 'chat-message-time';
        time.dateTime = message.created_at;
        time.textContent = formatChatTimestamp(message.created_at);
        heading.append(author, time);
        const body = doc.createElement('p');
        body.className = 'chat-message-body';
        body.textContent = message.body;
        item.append(heading, body);
        messageList.append(item);
        const empty = messageList.querySelector('.lounge-dm-history-empty');
        if (empty !== null)
            empty.hidden = true;
        if (followLatest)
            messageList.scrollTop = messageList.scrollHeight;
    }
    async function fetchMessages(userId, sinceId) {
        const headers = new Headers();
        if (etag !== null)
            headers.set('If-None-Match', etag);
        const query = sinceId === null ? '' : `?since=${sinceId}`;
        const response = await fetcher(`${apiBaseUrl}/lounge/dms/${userId}/messages${query}`, {
            headers,
            credentials: 'same-origin',
        });
        if (response.status === 304)
            return { messages: [], etag: response.headers.get('ETag') ?? etag };
        const payload = await response.json();
        if (!response.ok) {
            throw new ApiFailure(payload.error?.message ?? 'Could not load direct messages.', response.status);
        }
        return { messages: payload.messages ?? [], etag: response.headers.get('ETag') };
    }
    function schedulePoll(delay = POLL_INTERVAL_MS) {
        if (!active || recipient === null || !options.isVisible())
            return;
        stopPolling();
        pollTimer = window.setTimeout(() => {
            pollTimer = null;
            const currentRecipient = recipient;
            if (active && currentRecipient !== null)
                void pollMessages(currentRecipient.id);
        }, delay);
    }
    async function pollMessages(userId) {
        if (!active || recipient?.id !== userId || !options.isVisible())
            return;
        if (options.isDocumentHidden()) {
            schedulePoll(10_000);
            return;
        }
        try {
            const result = await fetchMessages(userId, latestMessageId);
            if (!active || recipient?.id !== userId)
                return;
            etag = result.etag;
            for (const message of result.messages)
                appendMessage(message);
        }
        catch (error) {
            if (!active || recipient?.id !== userId)
                return;
            if (error instanceof ApiFailure && error.status === 401) {
                options.onUnauthorized();
                return;
            }
            options.report(error instanceof Error ? error.message : 'Could not refresh direct messages.', true);
        }
        schedulePoll();
    }
    async function loadHistory(userId) {
        try {
            const result = await fetchMessages(userId, null);
            if (!active || recipient?.id !== userId)
                return;
            etag = result.etag;
            for (const message of result.messages)
                appendMessage(message);
            const empty = messageList?.querySelector('.lounge-dm-history-empty');
            if (empty !== null && empty !== undefined) {
                empty.textContent = 'No messages yet.';
                empty.hidden = messages.size > 0;
            }
        }
        catch (error) {
            if (!active || recipient?.id !== userId)
                return;
            if (error instanceof ApiFailure && error.status === 401) {
                options.onUnauthorized();
                return;
            }
            const empty = messageList?.querySelector('.lounge-dm-history-empty');
            if (empty !== null && empty !== undefined) {
                empty.textContent = 'Could not load messages.';
                empty.hidden = false;
            }
            options.report(error instanceof Error ? error.message : 'Could not load direct messages.', true);
        }
        schedulePoll();
    }
    async function sendMessage(event) {
        event.preventDefault();
        const currentRecipient = recipient;
        const body = composer?.value.trim() ?? '';
        if (currentRecipient === null || body === '' || sendButton === null)
            return;
        const currentSendButton = sendButton;
        currentSendButton.disabled = true;
        try {
            const result = await request(`/lounge/dms/${currentRecipient.id}/messages`, {
                method: 'POST',
                body: JSON.stringify({ body }),
            });
            if (recipient?.id !== currentRecipient.id)
                return;
            appendMessage(result.message);
            if (composer !== null)
                composer.value = '';
            etag = null;
            void loadConversations();
        }
        catch (error) {
            if (error instanceof ApiFailure && error.status === 401) {
                options.onUnauthorized();
                return;
            }
            options.report(error instanceof Error ? error.message : 'Could not send direct message.', true);
        }
        finally {
            currentSendButton.disabled = false;
        }
    }
    function renderConversation(member) {
        stopPolling();
        panelListeners?.abort();
        panelListeners = new AbortController();
        recipient = member;
        etag = null;
        latestMessageId = 0;
        followLatest = true;
        messages.clear();
        options.onSelected();
        selectConversationLink(member.id);
        options.panel.replaceChildren();
        options.panel.setAttribute('aria-labelledby', 'lounge-dm-conversation-heading');
        options.panel.hidden = false;
        const heading = doc.createElement('h3');
        heading.id = 'lounge-dm-conversation-heading';
        heading.className = 'chat-heading';
        heading.tabIndex = -1;
        heading.textContent = member.name;
        messageList = doc.createElement('div');
        messageList.className = 'chat-message-list lounge-message-list';
        messageList.setAttribute('aria-live', 'polite');
        const empty = doc.createElement('p');
        empty.className = 'chat-empty-state lounge-dm-history-empty';
        empty.setAttribute('role', 'status');
        empty.textContent = 'Loading messages…';
        messageList.append(empty);
        const form = doc.createElement('form');
        form.className = 'chat-composer lounge-composer form-stack';
        const label = doc.createElement('label');
        label.textContent = 'Message';
        composer = doc.createElement('textarea');
        composer.name = 'body';
        composer.rows = 2;
        composer.maxLength = 10_000;
        composer.placeholder = `Message ${member.name}…`;
        composer.required = true;
        composer.setAttribute('aria-label', 'Message');
        composer.addEventListener('keydown', (event) => options.submitFormOnEnter(event, form), { signal: panelListeners.signal });
        label.append(composer);
        const actions = doc.createElement('div');
        actions.className = 'chat-composer-actions';
        sendButton = doc.createElement('button');
        sendButton.className = 'button button-primary';
        sendButton.type = 'submit';
        sendButton.textContent = 'Send';
        actions.append(sendButton);
        form.append(label, actions);
        form.addEventListener('submit', (event) => { void sendMessage(event); }, { signal: panelListeners.signal });
        options.panel.append(heading, messageList, form);
        composer.focus();
        void loadHistory(member.id);
    }
    function close() {
        stopPolling();
        panelListeners?.abort();
        panelListeners = null;
        recipient = null;
        messageList = null;
        composer = null;
        sendButton = null;
        etag = null;
        latestMessageId = 0;
        followLatest = true;
        messages.clear();
        selectConversationLink(null);
        options.panel.hidden = true;
        options.panel.removeAttribute('aria-labelledby');
        options.panel.replaceChildren();
    }
    options.newMessageButton.addEventListener('click', () => { void openMemberPicker(); }, { signal: listeners.signal });
    options.previewToggle.addEventListener('change', () => {
        setPreviewPreference(options.previewToggle.checked);
    }, { signal: listeners.signal });
    options.memberFilter.addEventListener('input', renderMembers, { signal: listeners.signal });
    return {
        load: () => {
            close();
            active = true;
            loadPreviewPreference();
            void loadConversations();
        },
        stop: () => {
            active = false;
            close();
            members = [];
            options.links.replaceChildren(options.emptyState);
            options.emptyState.hidden = false;
            options.emptyState.textContent = 'No direct messages yet.';
            if (options.dialog.open)
                options.dialog.close();
        },
        close,
        hasActiveConversation: () => recipient !== null,
        messageList: () => messageList,
        messagesById: () => messages,
        focusComposer: () => composer?.focus(),
        isComposer: (target) => composer === target,
        setFollowLatest: (value) => { followLatest = value; },
        dispose: () => {
            active = false;
            close();
            listeners.abort();
        },
    };
}
