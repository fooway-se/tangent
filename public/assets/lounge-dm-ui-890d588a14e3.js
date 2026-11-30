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
    let replyHint = null;
    let cancelReply = null;
    let sendButton = null;
    let panelListeners = null;
    let pollTimer = null;
    let conversationPollTimer = null;
    let conversationLoadVersion = 0;
    let etag = null;
    let latestMessageId = 0;
    let followLatest = true;
    let showMessagePreviews = true;
    let replyParent = null;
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
    function hiddenConversationsKey() {
        const workspaceId = options.getWorkspaceId();
        const userId = options.getUserId();
        return workspaceId === null || userId === null
            ? null : `tangent:lounge-dm-hidden:${workspaceId}:${userId}`;
    }
    function readHiddenConversations() {
        const key = hiddenConversationsKey();
        if (key === null)
            return new Map();
        try {
            const raw = storage()?.getItem(key);
            if (raw === null || raw === undefined)
                return new Map();
            const parsed = JSON.parse(raw);
            if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed))
                return new Map();
            const hidden = new Map();
            for (const [peerId, messageId] of Object.entries(parsed)) {
                const userId = Number(peerId);
                const cursor = Number(messageId);
                if (Number.isSafeInteger(userId) && userId > 0 && Number.isSafeInteger(cursor) && cursor > 0) {
                    hidden.set(userId, cursor);
                }
            }
            return hidden;
        }
        catch {
            return new Map();
        }
    }
    function persistHiddenConversations(hidden) {
        const key = hiddenConversationsKey();
        if (key === null)
            return;
        try {
            storage()?.setItem(key, JSON.stringify(Object.fromEntries(hidden)));
        }
        catch {
            // A missing or full preference store should not affect direct messages.
        }
    }
    function clearHiddenConversation(userId) {
        const hidden = readHiddenConversations();
        if (!hidden.delete(userId))
            return;
        persistHiddenConversations(hidden);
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
        const hidden = readHiddenConversations();
        let hiddenStateChanged = false;
        const visibleConversations = conversations.filter((conversation) => {
            const hiddenThroughId = hidden.get(conversation.user_id);
            if (hiddenThroughId === undefined)
                return true;
            if (conversation.last_message_id > hiddenThroughId) {
                hidden.delete(conversation.user_id);
                hiddenStateChanged = true;
                return true;
            }
            return false;
        });
        if (hiddenStateChanged)
            persistHiddenConversations(hidden);
        options.emptyState.hidden = visibleConversations.length > 0;
        if (visibleConversations.length === 0) {
            options.emptyState.textContent = 'No visible conversations.';
            options.links.append(options.emptyState);
            return;
        }
        for (const conversation of visibleConversations) {
            const entry = doc.createElement('div');
            entry.className = 'lounge-dm-entry';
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
            const dismissButton = doc.createElement('button');
            dismissButton.className = 'lounge-dm-dismiss';
            dismissButton.type = 'button';
            dismissButton.textContent = '×';
            dismissButton.setAttribute('aria-label', `Hide conversation with ${conversation.name}`);
            dismissButton.title = 'Hide conversation';
            dismissButton.addEventListener('click', () => {
                const hidden = readHiddenConversations();
                hidden.set(conversation.user_id, conversation.last_message_id);
                persistHiddenConversations(hidden);
                if (recipient?.id === conversation.user_id) {
                    close();
                    options.onDismissed();
                }
                void loadConversations();
            });
            entry.append(button, dismissButton);
            options.links.append(entry);
        }
        updatePreviewVisibility();
    }
    async function loadConversations() {
        const version = ++conversationLoadVersion;
        try {
            const result = await request('/lounge/dms');
            if (!active || version !== conversationLoadVersion)
                return;
            renderConversations(result.conversations);
        }
        catch (error) {
            if (!active || version !== conversationLoadVersion)
                return;
            if (error instanceof ApiFailure && error.status === 401) {
                options.onUnauthorized();
                return;
            }
            options.report(error instanceof Error ? error.message : 'Could not load direct messages.', true);
        }
    }
    function stopConversationPolling() {
        if (conversationPollTimer !== null)
            window.clearTimeout(conversationPollTimer);
        conversationPollTimer = null;
    }
    function scheduleConversationPoll(delay = POLL_INTERVAL_MS) {
        if (!active || !options.isVisible())
            return;
        stopConversationPolling();
        conversationPollTimer = window.setTimeout(() => {
            conversationPollTimer = null;
            if (options.isDocumentHidden()) {
                scheduleConversationPoll(POLL_INTERVAL_MS * 2);
                return;
            }
            void loadConversations().finally(() => scheduleConversationPoll());
        }, delay);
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
                clearHiddenConversation(member.id);
                void loadConversations();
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
        item.tabIndex = -1;
        item.setAttribute('aria-keyshortcuts', 'j k ArrowUp ArrowDown Home End PageUp PageDown Enter r');
        item.addEventListener('focusin', () => options.selectMessage(message.id, false));
        item.addEventListener('click', (event) => {
            if (!(event.target instanceof HTMLElement) || event.target.closest('button') === null) {
                options.selectMessage(message.id);
            }
        });
        if (message.parent_id !== null) {
            const parent = messages.get(message.parent_id);
            if (parent !== undefined)
                updateMessageReplyCount(parent);
        }
        const heading = doc.createElement('div');
        heading.className = 'chat-message-heading';
        const avatar = doc.createElement('span');
        avatar.className = 'chat-message-avatar';
        avatar.setAttribute('aria-hidden', 'true');
        avatar.textContent = options.avatarInitials(message.author_name);
        const authorDetails = doc.createElement('span');
        authorDetails.className = 'chat-message-author';
        const author = doc.createElement('strong');
        author.textContent = message.author_name;
        const time = doc.createElement('time');
        time.className = 'chat-message-time';
        time.dateTime = message.created_at;
        time.textContent = formatChatTimestamp(message.created_at);
        authorDetails.append(author, time);
        const actions = doc.createElement('div');
        actions.className = 'chat-message-actions';
        const reply = doc.createElement('button');
        reply.className = 'button button-quiet chat-reply-button';
        reply.type = 'button';
        reply.textContent = 'Reply';
        reply.setAttribute('aria-label', `Reply to ${message.author_name}`);
        reply.addEventListener('click', () => {
            options.selectMessage(message.id, false);
            setReplyParent(message);
        });
        actions.append(reply);
        heading.append(avatar, authorDetails, actions);
        const body = doc.createElement('p');
        body.className = 'chat-message-body';
        body.textContent = message.body;
        item.append(heading);
        if (message.parent_id !== null) {
            const parentMessage = messages.get(message.parent_id);
            const parentAuthor = message.parent_author_name ?? parentMessage?.author_name ?? null;
            const parentBody = message.parent_body ?? parentMessage?.body ?? null;
            const parentExcerpt = parentBody === null ? '' : options.compactMessage(parentBody);
            const parentLabel = parentAuthor === null
                ? parentExcerpt || `Message #${message.parent_id}`
                : parentExcerpt === '' ? parentAuthor : `${parentAuthor}: ${parentExcerpt}`;
            const context = doc.createElement('button');
            context.className = 'chat-reply-context';
            context.type = 'button';
            context.textContent = `↳ ${parentLabel}`;
            context.title = `Reply to ${parentLabel}`;
            context.setAttribute('aria-label', `Jump to message #${message.parent_id}: ${parentLabel}`);
            context.addEventListener('click', () => { void focusMessageById(message.parent_id); });
            item.append(context);
        }
        item.append(body);
        const followingMessage = Array.from(messageList.children).find((child) => {
            const existingId = Number(child.dataset.messageId);
            return Number.isFinite(existingId) && existingId > message.id;
        });
        messageList.insertBefore(item, followingMessage ?? null);
        updateMessageReplyCount(message);
        const empty = messageList.querySelector('.lounge-dm-history-empty');
        if (empty !== null)
            empty.hidden = true;
        if (followLatest)
            messageList.scrollTop = messageList.scrollHeight;
    }
    function updateMessageReplyCount(message) {
        const item = messageList?.querySelector(`.chat-message[data-message-id="${message.id}"]`);
        if (item === null || item === undefined)
            return;
        const replies = Array.from(messages.values()).filter((candidate) => candidate.parent_id === message.id);
        const replyCount = Math.max(message.reply_count ?? 0, replies.length);
        const loadedFirstReplyId = replies.reduce((firstId, reply) => firstId === null || reply.id < firstId ? reply.id : firstId, null);
        const firstReplyId = message.first_reply_id === null || message.first_reply_id === undefined
            ? loadedFirstReplyId
            : loadedFirstReplyId === null ? message.first_reply_id : Math.min(message.first_reply_id, loadedFirstReplyId);
        message.reply_count = replyCount;
        message.first_reply_id = firstReplyId;
        const existing = item.querySelector('.chat-message-reply-count');
        if (replyCount === 0 || firstReplyId === null) {
            existing?.remove();
            return;
        }
        const button = existing ?? doc.createElement('button');
        button.className = 'chat-message-reply-count';
        button.type = 'button';
        button.dataset.firstReplyId = String(firstReplyId);
        const label = `${replyCount} ${replyCount === 1 ? 'reply' : 'replies'}`;
        button.textContent = label;
        button.title = `Show ${label} to ${message.author_name}'s message`;
        button.setAttribute('aria-label', `Jump to the first of ${label} to ${message.author_name}'s message`);
        if (existing === null) {
            button.addEventListener('click', () => {
                const targetId = Number(button.dataset.firstReplyId);
                if (Number.isSafeInteger(targetId))
                    void focusMessageById(targetId);
            });
            item.append(button);
        }
    }
    function setReplyParent(message) {
        if (composer === null || replyHint === null || cancelReply === null)
            return;
        replyParent = { id: message.id, name: message.author_name, body: message.body };
        replyHint.textContent = `Replying to ${message.author_name}: ${options.compactMessage(message.body)}`;
        replyHint.hidden = false;
        cancelReply.hidden = false;
        composer.focus();
    }
    function clearReplyParent() {
        replyParent = null;
        if (replyHint !== null) {
            replyHint.hidden = true;
            replyHint.textContent = '';
        }
        if (cancelReply !== null)
            cancelReply.hidden = true;
    }
    async function focusMessageById(messageId) {
        if (!Number.isSafeInteger(messageId) || messageId < 1 || messageList === null || recipient === null)
            return;
        const currentList = messageList;
        const currentRecipient = recipient;
        let target = currentList.querySelector(`.chat-message[data-message-id="${messageId}"]`);
        if (target === null) {
            try {
                const result = await request(`/lounge/dms/${currentRecipient.id}/messages?since=${messageId - 1}`);
                if (!active || recipient?.id !== currentRecipient.id || messageList !== currentList)
                    return;
                for (const message of result.messages)
                    appendMessage(message);
                target = currentList.querySelector(`.chat-message[data-message-id="${messageId}"]`);
            }
            catch (error) {
                options.report(error instanceof Error ? error.message : 'Could not open the replied-to direct message.', true);
                return;
            }
        }
        if (target === null) {
            options.report('The replied-to message is unavailable in this conversation.', true);
            return;
        }
        target.scrollIntoView({ behavior: 'smooth', block: 'center' });
        options.selectMessage(messageId);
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
        const messageBody = { body };
        if (replyParent !== null)
            messageBody.parent_id = replyParent.id;
        currentSendButton.disabled = true;
        try {
            const result = await request(`/lounge/dms/${currentRecipient.id}/messages`, {
                method: 'POST',
                body: JSON.stringify(messageBody),
            });
            if (recipient?.id !== currentRecipient.id)
                return;
            appendMessage(result.message);
            if (composer !== null)
                composer.value = '';
            clearReplyParent();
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
        replyParent = null;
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
        replyHint = doc.createElement('p');
        replyHint.className = 'chat-reply-hint';
        replyHint.hidden = true;
        const actions = doc.createElement('div');
        actions.className = 'chat-composer-actions';
        cancelReply = doc.createElement('button');
        cancelReply.className = 'button button-quiet';
        cancelReply.type = 'button';
        cancelReply.textContent = 'Cancel reply';
        cancelReply.hidden = true;
        cancelReply.addEventListener('click', clearReplyParent, { signal: panelListeners.signal });
        sendButton = doc.createElement('button');
        sendButton.className = 'button button-primary';
        sendButton.type = 'submit';
        sendButton.textContent = 'Send';
        actions.append(cancelReply, sendButton);
        form.append(label, replyHint, actions);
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
        replyParent = null;
        messageList = null;
        composer = null;
        replyHint = null;
        cancelReply = null;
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
    const unbindRealtime = options.realtime?.onUpdate(() => {
        if (active && options.isVisible())
            void loadConversations();
    }) ?? (() => undefined);
    return {
        load: () => {
            stopConversationPolling();
            close();
            active = true;
            loadPreviewPreference();
            void loadConversations();
            scheduleConversationPoll();
        },
        stop: () => {
            active = false;
            stopConversationPolling();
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
        setReplyParent,
        hasReplyParent: () => replyParent !== null,
        clearReplyParent,
        setFollowLatest: (value) => { followLatest = value; },
        dispose: () => {
            active = false;
            stopConversationPolling();
            close();
            listeners.abort();
            unbindRealtime();
        },
    };
}
