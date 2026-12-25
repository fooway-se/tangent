import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { resolveShortcut } from '../../public/assets/shortcuts.js';

const html = await readFile(new URL('../../public/app.html', import.meta.url), 'utf8');
const app = await readFile(new URL('../../frontend/src/app.ts', import.meta.url), 'utf8');
const openapi = await readFile(new URL('../../docs/openapi.yaml', import.meta.url), 'utf8');
const loungeChatUi = await readFile(new URL('../../frontend/src/lounge-chat-ui.ts', import.meta.url), 'utf8');
const loungeChannelsUi = await readFile(new URL('../../frontend/src/lounge-channels-ui.ts', import.meta.url), 'utf8');
const projectChatUi = await readFile(new URL('../../frontend/src/project-chat-ui.ts', import.meta.url), 'utf8');
const mentionsUi = await readFile(new URL('../../frontend/src/chat-mentions-ui.ts', import.meta.url), 'utf8');
const css = await readFile(new URL('../../public/assets/app.css', import.meta.url), 'utf8');
const shortcuts = await readFile(new URL('../../frontend/src/shortcuts.ts', import.meta.url), 'utf8');
const presence = await readFile(new URL('../../frontend/src/lounge-presence.ts', import.meta.url), 'utf8');
const loungeDmUi = await readFile(new URL('../../frontend/src/lounge-dm-ui.ts', import.meta.url), 'utf8').catch(() => '');

test('Lounge is a fixed workspace destination between Inbox and workspace admin', () => {
  const projectsNav = html.indexOf('id="projects-nav"');
  const inboxNav = html.indexOf('id="inbox-nav"');
  const loungeNav = html.indexOf('id="lounge-nav"');
  const adminNav = html.indexOf('id="admin-nav"');

  assert.ok(projectsNav < inboxNav && inboxNav < loungeNav && loungeNav < adminNav);
  assert.match(html, /id="lounge-nav"[^>]*>[\s\S]*Lounge[\s\S]*<\/button>/);
  assert.match(html, /id="lounge-nav-presence"/);
  assert.match(html, /id="lounge-view"[^>]*hidden/);
  assert.match(html, /id="lounge-latest-button"[^>]*class="chat-latest-button button button-quiet"[^>]*hidden/);
  assert.match(app, /function goToLounge\(/);
  assert.match(loungeChatUi, /\/lounge\/messages/);
});

test('Lounge presents General and project chats as simple channel links', () => {
  assert.match(html, /<nav id="lounge-channel-links"[^>]*aria-label="Lounge channels"/);
  assert.match(html, /id="lounge-general-channel-link"[^>]*href="#lounge-general-channel-panel"[^>]*aria-current="page"[^>]*><span class="lounge-channel-link-title"><span aria-hidden="true">#<\/span><span>General<\/span><\/span><\/a>/);
  assert.match(css, /\.lounge-channel-link-title\s*\{\s*display:\s*inline-flex;\s*align-items:\s*baseline;\s*gap:\s*0\.4em;/);
  assert.doesNotMatch(html, /class="lounge-channel-prefix"/);
  assert.doesNotMatch(loungeChannelsUi, /lounge-channel-prefix/);
  assert.doesNotMatch(css, /\.lounge-channel-prefix/);
  assert.match(css, /\.lounge-channel-entry\s*\{[^}]*display:\s*inline-flex/);
  assert.doesNotMatch(css, /\.lounge-channel-link\[aria-current="page"\]\s*\{[^}]*text-decoration:\s*underline/, 'selected channel uses color rather than an underline');
  assert.match(css, /\.lounge-channel-link:hover:not\(\[aria-current="page"\]\)/, 'hover underline excludes the selected channel');
  assert.match(html, /id="lounge-general-channel-panel"/);
  assert.match(app, /initLoungeChannelsUi\(/);
  assert.match(loungeChannelsUi, /\/events\?cursor=\$\{cursor\}/);
  assert.match(loungeChannelsUi, /request<\{ projects: Project\[\] \}>\('\/projects'\)/);
  assert.doesNotMatch(html, /role="tablist"[^>]*aria-label="Lounge channels"/);
});

test('Lounge separates one-to-one DMs from channels and starts them from a member picker', () => {
  const lounge = html.slice(html.indexOf('id="lounge-view"'), html.indexOf('id="project-view"'));
  const directMessagesPosition = lounge.indexOf('id="lounge-dm-section"');
  const channelLinksPosition = lounge.indexOf('id="lounge-channel-links"');
  const generalPanelPosition = lounge.indexOf('id="lounge-general-channel-panel"');
  assert.ok(directMessagesPosition < channelLinksPosition && channelLinksPosition < generalPanelPosition,
    'the DM group sits above channel links, with channels immediately before the chat panels');
  assert.match(lounge, /id="lounge-general-channel-link"/);
  assert.match(lounge, /id="lounge-dm-section"[^>]*class="panel lounge-dm-section"[^>]*aria-labelledby="lounge-dm-heading"/);
  assert.match(lounge, /<h2 id="lounge-dm-heading">Direct messages<\/h2>/);
  assert.match(lounge, /<h2 id="lounge-dm-heading">Direct messages<\/h2>[\s\S]*?class="form-check-label lounge-dm-preview-setting"[\s\S]*?id="lounge-new-dm-button"/);
  assert.match(lounge, /id="lounge-new-dm-button"[^>]*>New direct message<\/button>/);
  assert.match(lounge, /id="lounge-dm-preview-toggle"[^>]*type="checkbox"[^>]*checked/);
  assert.match(lounge, /<span>Show message previews<\/span>/);
  assert.match(lounge, /<nav id="lounge-dm-links"[^>]*aria-label="Direct messages"/);
  assert.match(lounge, /<section id="lounge-dm-panel"[^>]*hidden/);
  assert.match(lounge, /<dialog id="lounge-new-dm-dialog"/);
  assert.match(lounge, /<h2 id="lounge-new-dm-heading">New direct message<\/h2>/);
  assert.match(lounge, /id="lounge-dm-member-filter"[^>]*type="search"/);
  assert.match(lounge, /id="lounge-dm-member-list"/);
  assert.match(app, /initLoungeDmUi\(/);
  assert.match(loungeDmUi, /request<\{ conversations: LoungeDmConversation\[\] \}>\('\/lounge\/dms'\)/);
  assert.match(loungeDmUi, /\/lounge\/dms\/\$\{[^}]+\}\/messages/);
  assert.match(loungeDmUi, /request<\{ members: LoungeDmMember\[\] \}>\('\/lounge\/members'\)/);
  assert.match(loungeDmUi, /\.textContent\s*=/);
  assert.match(css, /\.lounge-dm-section\s*\{[^}]*width:\s*100%/);
  const dmLinksStyles = css.match(/\.lounge-dm-links\s*\{([^}]*)\}/)?.[1] ?? '';
  assert.match(dmLinksStyles, /display:\s*flex/);
  assert.match(dmLinksStyles, /flex-wrap:\s*wrap/);
  assert.doesNotMatch(dmLinksStyles, /overflow-x:\s*auto/);
  assert.match(css, /@media\s*\(max-width:\s*760px\)\s*\{[\s\S]*?\.lounge-dm-links\s*\{[^}]*flex-wrap:\s*nowrap;[^}]*overflow-x:\s*auto/);
  assert.match(css, /\.lounge-dm-section\.panel\s*\{[^}]*padding:\s*8px 12px/);
  assert.match(css, /\.lounge-dm-entry\s*\{[^}]*max-width:\s*270px;[^}]*flex:\s*1 1 200px/);
  const dmEntryStyles = css.match(/\.lounge-dm-entry\s*\{([^}]*)\}/)?.[1] ?? '';
  const dmLinkStyles = css.match(/\.lounge-dm-link\s*\{([^}]*)\}/)?.[1] ?? '';
  const dmDismissStyles = css.match(/\.lounge-dm-dismiss\s*\{([^}]*)\}/)?.[1] ?? '';
  assert.doesNotMatch(dmEntryStyles, /border-bottom\s*:/);
  assert.match(dmLinkStyles, /max-width:\s*none;[^}]*flex:\s*1 1 auto;[^}]*padding:\s*6px 0;[^}]*border-bottom:\s*1px solid var\(--screen-line\)/);
  assert.match(dmDismissStyles, /border-bottom:\s*1px solid var\(--screen-line\)/);
  assert.match(dmDismissStyles, /background:\s*var\(--screen-panel\)/);
  assert.match(css, /@media\s*\(max-width:\s*760px\)\s*\{[\s\S]*?\.lounge-dm-entry\s*\{[^}]*flex:\s*0 0 min\(280px, 82vw\)/);
  assert.match(css, /\.lounge-dm-dismiss\s*\{[^}]*opacity:\s*0;[^}]*visibility:\s*hidden/);
  assert.match(css, /\.lounge-dm-entry:hover \.lounge-dm-dismiss,[^\{]+\{[^}]*opacity:\s*1;[^}]*visibility:\s*visible/);
  const dismissHoverStyles = css.match(/\.lounge-dm-entry:hover \.lounge-dm-dismiss,[^\{]+\{([^}]*)\}/)?.[1] ?? '';
  assert.match(dismissHoverStyles, /color:\s*var\(--screen-ink\)/);
  assert.match(dismissHoverStyles, /background:\s*var\(--screen-hover\)/);
  assert.match(css, /@media\s*\(hover:\s*none\)\s*\{[\s\S]*?\.lounge-dm-dismiss\s*\{[^}]*opacity:\s*1;[^}]*visibility:\s*visible/);
  assert.match(css, /\.lounge-dm-link \.chat-message-body\s*\{[^}]*font-size:\s*12px/);
  assert.match(css, /\.lounge-dm-preview-setting\s*\{[^}]*margin-left:\s*auto/);
  assert.match(loungeDmUi, /className = 'chat-message lounge-dm-link'/);
  assert.match(loungeDmUi, /className = 'lounge-dm-dismiss'/);
  assert.match(loungeDmUi, /entry\.append\(button, dismissButton\)/);
  assert.match(loungeDmUi, /className = 'chat-message-avatar'/);
  assert.match(loungeDmUi, /className = 'chat-message-body'/);
  assert.doesNotMatch(css, /\.lounge-dm-avatar\s*\{/);
  assert.doesNotMatch(css, /\.lounge-dm-section-heading \.button\s*\{[^}]*margin-left:\s*auto/);
  assert.doesNotMatch(lounge, /Group direct messages/i);
});

test('Lounge General chat has the same simple titlebar style as project chats', () => {
  assert.match(html, /<section id="lounge-general-channel-panel"[^>]*aria-labelledby="lounge-general-channel-heading">[\s\S]*?<h3 id="lounge-general-channel-heading" class="chat-heading" tabindex="-1"><span class="chat-channel-name"><span class="chat-channel-hash" aria-hidden="true">#<\/span><span>General<\/span><\/span><\/h3>/);
});

test('Lounge can be opened with the workspace g-l shortcut', () => {
  assert.match(shortcuts, /key === 'l' && context\.hasWorkspace && context\.canNavigateWorkspace !== false\) return 'lounge'/);
  assert.equal(resolveShortcut({
    key: 'l', ctrlKey: false, metaKey: false, altKey: false, shiftKey: false,
  }, {
    targetIsEditable: false,
    goPrefixPending: true,
    hasWorkspace: true,
    canSwitchWorkspace: false,
    canAdmin: false,
    hasProject: false,
    projectListVisible: false,
    inboxListVisible: false,
    hasSelectedInboxIssue: false,
    issueFilterFocused: false,
    hasSelectedProject: false,
    issueListVisible: false,
    issueDetailVisible: false,
    hasSelectedIssue: false,
    hasLatestChatMessage: false,
    chatMessagesFocused: false,
    hasSelectedChatMessage: false,
    issueDiscussionMessagesFocused: false,
    hasSelectedIssueDiscussionMessage: false,
    issueGroupFocused: false,
    statusHistoryFocused: false,
    textInputFocused: false,
    modalOpen: false,
    canDismiss: false,
  }), 'lounge');
});

test('Lounge composer uses the project chat mention autocomplete for workspace members', () => {
  assert.match(html, /id="lounge-mention-suggestions"[^>]*role="listbox"/);
  assert.match(loungeChatUi, /initChatMentionsUi\(\{[\s\S]*?input: loungeInput,[\s\S]*?list: loungeMentionList,[\s\S]*?scope: 'workspace'/);
  assert.match(mentionsUi, /function updateMentionSuggestions\(/);
  assert.match(loungeChatUi, /request<\{ members: LoungeMentionMember\[\] \}>\('\/lounge\/members'\)/);
  assert.match(mentionsUi, /filterMentionMembers\(members, query\.query/);
  assert.match(mentionsUi, /replaceMentionQuery\(input\.value, activeQuery, member\.name\)/);
  assert.match(mentionsUi, /function handleMentionKeydown[<(]/);
  assert.match(loungeChatUi, /mentions\.onKeydown\(event\)/);
  assert.match(projectChatUi, /initChatMentionsUi\(\{[\s\S]*?input,[\s\S]*?list: mentionList,[\s\S]*?scope: 'project'/);
  assert.match(projectChatUi, /mentions\.onKeydown\(event\)/);
  assert.match(mentionsUi, /return handleMentionKeydown\(\s*event,\s*input,\s*list/);
  assert.match(loungeChatUi, /splitMentions\(message\.body, members\)/);
  assert.match(loungeChatUi, /chat-message-mention/);
  assert.match(mentionsUi, /event\.key === 'ArrowDown'/);
});

test('Lounge shows the names of teammates who are currently present', () => {
  assert.match(html, /id="lounge-presence"[^>]*role="status"/);
  assert.match(presence, /function renderLoungePresence\(/);
  assert.match(presence, /className = 'lounge-presence-person'/);
  assert.match(presence, /request<\{ members: LoungePresenceMember\[\] \}>\('\/lounge\/presence'/);
  assert.match(presence, /const POLL_INTERVAL_MS = 15_000/);
  assert.match(app, /loungePresenceUi\.pollLoungePresence\(\)/);
});

test('Lounge messages use relative calendar days in their timestamps', () => {
  assert.match(loungeChatUi, /import \{ formatChatTimestamp \} from '\.\/chat-time\.js'/);
  assert.match(loungeChatUi, /time\.textContent = formatChatTimestamp\(message\.created_at\)/);
});

test('Lounge messages can be replied to and the selected parent is sent with the reply', () => {
  const append = loungeChatUi.slice(loungeChatUi.indexOf('function appendMessage('), loungeChatUi.indexOf('async function loadNow('));

  assert.match(append, /message\.parent_id === null \? 'chat-message' : 'chat-message chat-reply'/);
  assert.match(append, /textContent = 'Reply'/);
  assert.match(append, /setReplyParent\(message\)/);
  assert.match(append, /chat-reply-context/);
  assert.match(loungeChatUi, /function setReplyParent\(/);
  assert.match(loungeChatUi, /if \(replyParent !== null\) messageBody\.parent_id = replyParent\.id/);
  assert.match(loungeChatUi, /JSON\.stringify\(messageBody\)/);
  assert.match(html, /id="lounge-reply-hint"/);
  assert.match(html, /id="lounge-cancel-reply"/);
});

test('DM reply support is part of the OpenAPI request contract', () => {
  const dmOperation = openapi.slice(
    openapi.indexOf('  /lounge/dms/{userId}/messages:'),
    openapi.indexOf('  /lounge/messages:'),
  );
  const sendOperation = dmOperation.slice(dmOperation.indexOf('    post:'));
  assert.match(sendOperation, /optional parent_id replies to a message in this conversation/);
  assert.match(sendOperation, /parent_id: \{ type: integer, minimum: 1/);
});

test('Lounge presence stays visible in navigation without adding the viewer to presence', () => {
  assert.match(presence, /async function pollWorkspacePresence\(/);
  assert.match(presence, /request<\{ members: LoungePresenceMember\[\] \}>\('\/lounge\/presence'\)/);
  assert.match(presence, /function renderNavigationPresence\(/);
  assert.match(presence, /loungeNavPresenceBadge/);
  assert.match(presence, /member\.id !== options\.getUser\(\)\?\.id/);
});

test('Lounge presence indicator matches the Lounge button label color', () => {
  assert.match(css, /\.lounge-nav-presence \{[^}]*color: var\(--key-ink, var\(--case-ink\)\)/);
  assert.match(css, /\.lounge-nav-presence::before \{[^}]*background: currentColor; box-shadow: none/);
  assert.match(css, /#lounge-nav\.is-active #lounge-nav-presence \{ color: var\(--accent-ink\); \}/);
  assert.match(css, /:root\[data-theme="coco-2"\] #lounge-nav\.is-active #lounge-nav-presence\s*\{\s*color:\s*var\(--special-key-ink\);\s*\}/);
});
