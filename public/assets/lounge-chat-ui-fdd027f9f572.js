import { renderChatReplyCount } from './chat-reply-ui-5a9cd1bc8f96.js';
import { requireElements } from './dom-helpers-9f1a9b7fffe4.js';
import { ApiFailure, api, apiBaseUrl, fetchConditional } from './api-e91bd669ba49.js';
import { bindRealtimePolling, shouldUsePolling } from './realtime-polling-9539ddcb4474.js';
import { splitMentions } from './chat-mentions-ccd8a795416a.js';
import { initChatMentionsUi } from './chat-mentions-ui-b353d6b8da14.js';
import { formatChatTimestamp } from './chat-time-257fc92db8bc.js';
export function initLoungeChatUi(options) {
    const doc = options.doc ?? document;
    const required = requireElements(doc, 'Lounge');
    const request = options.request ?? api;
    const fetcher = options.fetcher ?? fetch;
    const loungeView = required('#lounge-view');
    const loungeMessageList = required('#lounge-message-list');
    const loungeEmptyState = required('#lounge-empty-state');
    const loungeLatestButton = required('#lounge-latest-button');
    const loungeForm = required('#lounge-form');
    const loungeInput = required('#lounge-input');
    const loungeMentionList = required('#lounge-mention-suggestions');
    const loungeReplyHint = required('#lounge-reply-hint');
    const loungeCancelReply = required('#lounge-cancel-reply');
    const listeners = new AbortController();
    let active = false;
    let pollTimer = null;
    let cursor = 0;
    let etag = null;
    let pollDelay = 1000;
    let followLatest = true;
    let members = [];
    const messages = new Map();
    let replyParent = null;
    const mentions = initChatMentionsUi({
        doc,
        input: loungeInput,
        list: loungeMentionList,
        getMembers: () => members,
        getUserId: options.getUserId,
        optionPrefix: 'lounge-mention-option',
        scope: 'workspace',
        signal: listeners.signal,
    });
    function isActive() {
        return active;
    }
    function stop() {
        active = false;
        options.onActiveChange(false);
        options.onSelectionCleared();
        if (pollTimer !== null)
            window.clearTimeout(pollTimer);
        pollTimer = null;
        options.presence.stopLoungePolling();
        members = [];
        clearReplyParent();
        messages.clear();
        mentions.reset();
        loungeMessageList.replaceChildren(loungeEmptyState);
        loungeEmptyState.hidden = false;
        loungeLatestButton.hidden = true;
    }
    function isNearLatestMessage() {
        return loungeMessageList.scrollHeight - loungeMessageList.scrollTop
            - loungeMessageList.clientHeight <= 24;
    }
    function updateLatestButton() {
        loungeLatestButton.hidden = isNearLatestMessage();
    }
    function scrollToLatest() {
        loungeMessageList.scrollTop = loungeMessageList.scrollHeight;
        followLatest = true;
        updateLatestButton();
    }
    function schedulePoll(delay = pollDelay) {
        if (!active)
            return;
        if (!shouldUsePolling(options.realtime)) {
            if (pollTimer !== null)
                window.clearTimeout(pollTimer);
            pollTimer = null;
            return;
        }
        if (pollTimer !== null)
            window.clearTimeout(pollTimer);
        pollTimer = window.setTimeout(() => {
            pollTimer = null;
            if (active)
                void pollNow();
        }, delay);
    }
    function appendMessage(message, scrollToBottom = false) {
        if (loungeMessageList.querySelector(`[data-message-id="${message.id}"]`) !== null)
            return;
        const item = doc.createElement('article');
        item.className = message.parent_id === null ? 'chat-message' : 'chat-message chat-reply';
        item.dataset.messageId = String(message.id);
        item.tabIndex = -1;
        item.setAttribute('aria-keyshortcuts', 'j k ArrowUp ArrowDown Home End PageUp PageDown Enter r');
        item.addEventListener('focusin', () => options.selectMessage(message.id, false));
        item.addEventListener('click', (event) => {
            if (!(event.target instanceof HTMLElement) || event.target.closest('button') === null) {
                options.selectMessage(message.id);
            }
        });
        messages.set(message.id, message);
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
        reply.addEventListener('click', () => setReplyParent(message));
        actions.append(reply);
        heading.append(avatar, authorDetails, actions);
        const body = doc.createElement('p');
        body.className = 'chat-message-body';
        for (const segment of splitMentions(message.body, members)) {
            if (segment.memberId === null) {
                body.append(doc.createTextNode(segment.text));
            }
            else {
                const mention = doc.createElement('mark');
                mention.className = 'chat-message-mention';
                mention.dataset.memberId = String(segment.memberId);
                mention.textContent = segment.text;
                body.append(mention);
            }
        }
        item.append(heading);
        if (message.parent_id !== null) {
            const parentAuthor = message.parent_author_name ?? messages.get(message.parent_id)?.author_name ?? null;
            const parentBody = message.parent_body ?? messages.get(message.parent_id)?.body ?? null;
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
            context.addEventListener('click', () => void focusMessageById(message.parent_id));
            item.append(context);
        }
        item.append(body);
        loungeMessageList.append(item);
        updateMessageReplyCount(message);
        loungeEmptyState.hidden = true;
        if (scrollToBottom)
            scrollToLatest();
        else
            updateLatestButton();
    }
    function updateMessageReplyCount(message) {
        renderChatReplyCount(doc, loungeMessageList, messages.values(), message, focusMessageById);
    }
    function setReplyParent(message) {
        replyParent = { id: message.id, name: message.author_name, body: message.body };
        loungeReplyHint.textContent = `Replying to ${message.author_name}: ${options.compactMessage(message.body)}`;
        loungeReplyHint.hidden = false;
        loungeCancelReply.hidden = false;
        loungeInput.focus();
    }
    function clearReplyParent() {
        replyParent = null;
        loungeReplyHint.hidden = true;
        loungeReplyHint.textContent = '';
        loungeCancelReply.hidden = true;
    }
    async function focusMessageById(messageId) {
        if (!Number.isSafeInteger(messageId) || messageId < 1)
            return;
        let sourceMessage = loungeMessageList.querySelector(`.chat-message[data-message-id="${messageId}"]`);
        if (sourceMessage === null) {
            try {
                const result = await request(`/lounge/messages?since=${messageId - 1}`);
                if (!active || !options.isVisible())
                    return;
                for (const message of result.messages)
                    appendMessage(message);
                sourceMessage = loungeMessageList.querySelector(`.chat-message[data-message-id="${messageId}"]`);
            }
            catch (error) {
                options.report(error instanceof Error ? error.message : 'Could not open the replied-to Lounge message.', true);
                return;
            }
        }
        if (sourceMessage === null) {
            options.report('The replied-to message is unavailable in the Lounge.', true);
            return;
        }
        loungeMessageList.querySelector('.is-chat-source')?.classList.remove('is-chat-source');
        sourceMessage.classList.add('is-chat-source');
        sourceMessage.scrollIntoView({ behavior: 'smooth', block: 'center' });
        sourceMessage.focus();
    }
    async function loadNow() {
        stop();
        active = true;
        options.onActiveChange(true);
        options.presence.resetLoungeStatus();
        options.presence.setLoungePresenceStatus('Checking who’s here…', 'checking');
        void options.presence.pollLoungePresence();
        cursor = 0;
        etag = null;
        pollDelay = 1000;
        followLatest = true;
        loungeMessageList.replaceChildren(loungeEmptyState);
        loungeEmptyState.hidden = false;
        loungeEmptyState.textContent = 'Loading messages…';
        loungeLatestButton.hidden = true;
        try {
            const [result, membersResult] = await Promise.all([
                request('/lounge/messages'),
                request('/lounge/members'),
            ]);
            if (!active || !options.isVisible())
                return;
            members = membersResult.members;
            for (const message of result.messages) {
                cursor = Math.max(cursor, message.id);
                appendMessage(message);
            }
            if (messages.size === 0)
                loungeEmptyState.textContent = 'No messages yet.';
            scrollToLatest();
            void pollNow();
        }
        catch (error) {
            if (!active)
                return;
            if (error instanceof ApiFailure && error.status === 401) {
                options.onUnauthorized();
                return;
            }
            loungeEmptyState.textContent = 'Could not load messages.';
            options.report(error instanceof Error ? error.message : 'Could not load the Lounge.', true);
            schedulePoll(5000);
        }
    }
    async function pollNow() {
        if (!active || !options.isVisible())
            return;
        if (pollTimer !== null)
            window.clearTimeout(pollTimer);
        pollTimer = null;
        if (options.isDocumentHidden()) {
            pollDelay = Math.min(10_000, Math.max(5_000, pollDelay * 1.5));
            schedulePoll();
            return;
        }
        try {
            const { response, notModified } = await fetchConditional(fetcher, `${apiBaseUrl}/lounge/messages?since=${cursor}`, etag);
            if (!active)
                return;
            if (notModified) {
                pollDelay = Math.min(10_000, pollDelay * 1.5);
            }
            else {
                const payload = await response.json();
                if (!active)
                    return;
                if (!response.ok)
                    throw new ApiFailure(payload.error?.message ?? 'Could not load the Lounge.', response.status);
                etag = response.headers.get('ETag');
                const received = payload.messages ?? [];
                for (const message of received) {
                    cursor = Math.max(cursor, message.id);
                    appendMessage(message, followLatest);
                }
                pollDelay = received.length > 0 ? 1000 : Math.min(10_000, pollDelay * 1.5);
            }
            if (messages.size === 0)
                loungeEmptyState.textContent = 'No messages yet.';
        }
        catch (error) {
            if (!active)
                return;
            if (error instanceof ApiFailure && error.status === 401) {
                options.onUnauthorized();
                return;
            }
            options.report(error instanceof Error ? error.message : 'Could not load the Lounge.', true);
            pollDelay = Math.min(10_000, pollDelay * 1.5);
        }
        if (active)
            schedulePoll();
    }
    async function sendMessage(event) {
        event.preventDefault();
        const body = loungeInput.value.trim();
        if (body === '')
            return;
        const sendButton = loungeForm.querySelector('button[type="submit"]');
        if (sendButton !== null)
            sendButton.disabled = true;
        try {
            const messageBody = { body };
            if (replyParent !== null)
                messageBody.parent_id = replyParent.id;
            const result = await request('/lounge/messages', {
                method: 'POST',
                body: JSON.stringify(messageBody),
            });
            if (!active)
                return;
            cursor = Math.max(cursor, result.message.id);
            appendMessage(result.message, true);
            loungeInput.value = '';
            clearReplyParent();
            mentions.reset();
            etag = null;
            pollDelay = 1000;
            schedulePoll(0);
        }
        catch (error) {
            if (error instanceof ApiFailure && error.status === 401) {
                options.onUnauthorized();
                return;
            }
            options.report(error instanceof Error ? error.message : 'Could not send the Lounge message.', true);
        }
        finally {
            if (sendButton !== null)
                sendButton.disabled = false;
        }
    }
    function resume() {
        if (!active)
            return;
        pollDelay = 1000;
        if (options.realtime?.isConnected())
            void pollNow();
        else
            schedulePoll(0);
    }
    loungeMessageList.addEventListener('scroll', () => {
        followLatest = isNearLatestMessage();
        updateLatestButton();
    }, { signal: listeners.signal });
    loungeLatestButton.addEventListener('click', scrollToLatest, { signal: listeners.signal });
    loungeForm.addEventListener('submit', (event) => void sendMessage(event), { signal: listeners.signal });
    loungeCancelReply.addEventListener('click', clearReplyParent, { signal: listeners.signal });
    loungeInput.addEventListener('keydown', (event) => {
        if (!mentions.onKeydown(event))
            options.submitFormOnEnter(event, loungeForm);
    }, { signal: listeners.signal });
    const unbindRealtime = bindRealtimePolling({
        realtime: options.realtime,
        isActive: () => active && options.isVisible(),
        pausePolling: () => {
            if (pollTimer !== null)
                window.clearTimeout(pollTimer);
            pollTimer = null;
        },
        resumePolling: () => schedulePoll(0),
        refresh: () => { void pollNow(); },
    });
    return {
        isActive,
        load: () => { void loadNow(); },
        stop,
        resume,
        hasReplyParent: () => replyParent !== null,
        setReplyParent,
        clearReplyParent,
        messagesById: () => messages,
        focusComposer: () => loungeInput.focus(),
        setFollowLatest: (value) => { followLatest = value; },
        isComposer: (target) => target === loungeInput,
        dispose: () => {
            unbindRealtime();
            listeners.abort();
            stop();
        },
    };
}
