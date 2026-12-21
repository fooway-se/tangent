import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { resolveShortcut, shouldSendChatOnEnter } from '../../public/assets/shortcuts.js';

const html = await readFile(new URL('../../public/app.html', import.meta.url), 'utf8');
const app = await readFile(new URL('../../frontend/src/app.ts', import.meta.url), 'utf8');
const goPrefixUi = await readFile(new URL('../../frontend/src/go-prefix-ui.ts', import.meta.url), 'utf8');
const keyboardHintsUi = await readFile(new URL('../../frontend/src/keyboard-hints-ui.ts', import.meta.url), 'utf8');
const paletteCommands = await readFile(new URL('../../frontend/src/command-palette-commands.ts', import.meta.url), 'utf8');
const workspaceAdminUi = await readFile(new URL('../../frontend/src/workspace-admin-ui.ts', import.meta.url), 'utf8');
const loungeChatUi = await readFile(new URL('../../frontend/src/lounge-chat-ui.ts', import.meta.url), 'utf8');
const loungeDmUi = await readFile(new URL('../../frontend/src/lounge-dm-ui.ts', import.meta.url), 'utf8');
const projectChatUi = await readFile(new URL('../../frontend/src/project-chat-ui.ts', import.meta.url), 'utf8');
const inboxUi = await readFile(new URL('../../frontend/src/inbox-ui.ts', import.meta.url), 'utf8');
const themeUi = await readFile(new URL('../../frontend/src/theme-ui.ts', import.meta.url), 'utf8');
const milestoneUi = await readFile(new URL('../../frontend/src/milestone-ui.ts', import.meta.url), 'utf8');
const summaryUi = await readFile(new URL('../../frontend/src/client-summary-ui.ts', import.meta.url), 'utf8');
const workspacePickerUi = await readFile(new URL('../../frontend/src/workspace-picker-ui.ts', import.meta.url), 'utf8');
const issueAiPromptUi = await readFile(new URL('../../frontend/src/issue-ai-prompt-ui.ts', import.meta.url), 'utf8');
const issueDiscussionUi = await readFile(new URL('../../frontend/src/issue-discussion-ui.ts', import.meta.url), 'utf8');
const issueRelatedUi = await readFile(new URL('../../frontend/src/issue-related-ui.ts', import.meta.url), 'utf8');
const baseContext = {
  targetIsEditable: false,
  goPrefixPending: false,
  hasWorkspace: true,
  canSwitchWorkspace: true,
  canAdmin: false,
  canRoadmap: true,
  hasProject: false,
  projectListVisible: false,
  inboxListVisible: false,
  hasSelectedInboxIssue: false,
  hasSelectedProject: false,
  issueListVisible: false,
  issueDetailVisible: false,
  hasSelectedIssue: false,
  hasLatestChatMessage: false,
  chatMessagesFocused: false,
  hasSelectedChatMessage: false,
  issueGroupFocused: false,
  canDismiss: false,
};

function resolve(key, overrides = {}, modifiers = {}) {
  return resolveShortcut({
    key,
    ctrlKey: false,
    metaKey: false,
    altKey: false,
    shiftKey: false,
    ...modifiers,
  }, { ...baseContext, ...overrides });
}

test('command palette works with Control or Meta even in an editable field', () => {
  const editable = { targetIsEditable: true };
  assert.equal(resolve('k', editable, { ctrlKey: true }), 'command-palette');
  assert.equal(resolve('k', editable, { metaKey: true }), 'command-palette');
});

test('t focuses the theme selector from any view and stays inactive while typing', () => {
  assert.equal(resolve('t', { hasWorkspace: false }), 'theme-selector');
  assert.equal(resolve('T', { hasWorkspace: true, projectListVisible: true }), 'theme-selector');
  assert.equal(resolve('t', { hasWorkspace: false, targetIsEditable: true }), null);
  assert.match(app, /case 'theme-selector':\s*themeUi\.focusSelector\(\);/);
  assert.match(themeUi, /function focusSelector\(\)[\s\S]*closest\('\[hidden\]'\)[\s\S]*getClientRects\(\)\.length/);
  assert.equal((html.match(/class="theme-select" aria-label="Theme" aria-keyshortcuts="t"/g) ?? []).length, 3);
  assert.match(html, /<dt><kbd>t<\/kbd><\/dt><dd>Focus the theme selector<\/dd>/);
  assert.ok((html.match(/<kbd>t<\/kbd> Theme/g) ?? []).length >= 2);
});

test('keyboard hint toggling does not announce redundant status text', () => {
  const toggle = app.slice(app.indexOf('function toggleKeyboardHints'), app.indexOf('function showSignedOut'));
  assert.match(keyboardHintsUi, /preferenceEnabled = !preferenceEnabled/);
  assert.match(keyboardHintsUi, /updateVisibility\(\)/);
  assert.match(toggle, /keyboardHintsUi\.toggle\(\)/);
  assert.doesNotMatch(toggle, /report\(/);
});

test('b toggles the project chat and g then c restores and focuses it', () => {
  assert.equal(resolve('b', { canToggleProjectChat: true }), 'toggle-project-chat');
  assert.equal(resolve('B', { canToggleProjectChat: true }), 'toggle-project-chat');
  assert.equal(resolve('b', { canToggleProjectChat: false }), null);
  assert.equal(resolve('b', { canToggleProjectChat: true, targetIsEditable: true }), null);
  assert.equal(resolve('b', { canToggleProjectChat: true }, { ctrlKey: true }), null);
  assert.equal(resolve('c', { goPrefixPending: true, hasProject: true }), 'chat');
  assert.match(app, /function toggleProjectChat\(\)[\s\S]*setProjectChatVisible\(!projectChatVisible\)/);
  assert.match(app, /case 'toggle-project-chat': toggleProjectChat\(\);/);
  assert.match(app, /function focusProjectChat\(\)[\s\S]*setProjectChatVisible\(true\)/);
  assert.match(html, /<kbd>b<\/kbd> Show\/hide chat/);
  assert.match(html, /<dt><kbd>b<\/kbd><\/dt><dd>Show or hide project chat/);
});

test('workspace shortcuts are unavailable on the sign-in screen', () => {
  assert.equal(resolve('k', { hasWorkspace: false }, { ctrlKey: true }), null);
  assert.equal(resolve('?', { hasWorkspace: false }), null);
});

test('guest shortcuts stay within the guest shell while workspace switching remains available', () => {
  const guest = { canNavigateWorkspace: false, canShowShortcutHelp: false, canSwitchWorkspace: true };
  assert.equal(resolve('k', guest, { ctrlKey: true }), 'command-palette');
  assert.equal(resolve('?', guest), null);
  assert.equal(resolve('g', { ...guest, canSwitchWorkspace: false }), null);
  assert.equal(resolve('g', guest), 'await-projects-key');
  assert.equal(resolve('p', { ...guest, goPrefixPending: true }), null);
  assert.equal(resolve('n', { ...guest, goPrefixPending: true }), null);
  assert.equal(resolve('l', { ...guest, goPrefixPending: true }), null);
  assert.equal(resolve('w', { ...guest, goPrefixPending: true }), 'workspace-switcher');
  assert.match(app, /canNavigateWorkspace:[\s\S]*activeUser\.role !== 'guest'/);
  assert.match(app, /canShowShortcutHelp:[\s\S]*activeUser\.role !== 'guest'/);
});

test('single-key actions stay inactive while typing', () => {
  assert.equal(resolve('c', { hasProject: true, issueListVisible: true, targetIsEditable: true }), null);
  assert.equal(resolve('?', { targetIsEditable: true, shiftKey: true }), null);
});

test('issue navigation and actions depend on the current issue selection', () => {
  const issueList = { issueListVisible: true, hasSelectedIssue: true };
  assert.equal(resolve('j', issueList), 'next');
  assert.equal(resolve('k', issueList), 'previous');
  assert.equal(resolve('Enter', issueList), 'open-selected');
  assert.equal(resolve('e', issueList), 'edit-selected');
  assert.equal(resolve('s', issueList), 'focus-status');
  assert.equal(resolve('c', { hasProject: true, issueListVisible: true }), 'create-issue');
  assert.equal(resolve('j'), null);
  assert.equal(resolve('Enter', { issueListVisible: true }), null);
});

test('issue navigation continues from a focused group heading', () => {
  const group = { issueGroupFocused: true, issueListVisible: true, targetIsEditable: true };
  assert.equal(resolve('ArrowDown', group), 'next');
  assert.equal(resolve('j', group), 'next');
  assert.equal(resolve('ArrowUp', group), 'previous');
  assert.equal(resolve('k', group), 'previous');
  assert.match(app, /issueGroupFocused:\s*target instanceof HTMLElement && target\.closest\('\.issue-group > summary'\) !== null/);
  assert.match(app, /moveIssueSelectionFromGroup\(direction\)/);
  assert.match(app, /function moveIssueSelectionFromGroup\(direction: -1 \| 1\)/);
});

test('project list uses the same j, k, Enter navigation pattern', () => {
  const projects = { projectListVisible: true, hasSelectedProject: true };
  assert.equal(resolve('j', projects), 'next-project');
  assert.equal(resolve('k', projects), 'previous-project');
  assert.equal(resolve('Enter', projects), 'open-selected-project');
  assert.equal(resolve('Enter', { projectListVisible: true }), null);
});

test('Inbox navigation uses g then n and the shared issue-list keys', () => {
  const inbox = { inboxListVisible: true, hasSelectedInboxIssue: true };
  assert.equal(resolve('n', { goPrefixPending: true }), 'inbox');
  assert.equal(resolve('j', inbox), 'next');
  assert.equal(resolve('k', inbox), 'previous');
  assert.equal(resolve('Home', inbox), 'first-issue');
  assert.equal(resolve('End', inbox), 'last-issue');
  assert.equal(resolve('PageUp', inbox), 'page-up');
  assert.equal(resolve('PageDown', inbox), 'page-down');
  assert.equal(resolve('Enter', inbox), 'open-selected');
  assert.equal(resolve('Enter', { inboxListVisible: true }), null);
});

test('issue detail and chat shortcuts run only when their targets exist', () => {
  assert.equal(resolve('e', { issueDetailVisible: true, hasSelectedIssue: true }), 'edit-selected');
  assert.equal(resolve('s', { issueDetailVisible: true, hasSelectedIssue: true }), 'focus-status');
  assert.equal(resolve('i', { hasLatestChatMessage: true }), 'issue-from-latest-message');
  assert.equal(resolve('i'), null);
});

test('the g then p sequence returns to the project list and Escape dismisses transient views', () => {
  assert.equal(resolve('g', { hasWorkspace: true }), 'await-projects-key');
  assert.equal(resolve('p', { goPrefixPending: true }), 'projects');
  assert.equal(resolve('g', { hasWorkspace: false }), null);
  assert.equal(resolve('Escape', { canDismiss: true }), 'dismiss');
  assert.equal(resolve('Escape'), null);
});

test('Escape collapses focused issue status history before leaving issue detail', () => {
  assert.equal(resolve('Escape', { statusHistoryFocused: true, canDismiss: true }), 'collapse-status-history');
  assert.equal(resolve('Escape', { statusHistoryFocused: false, canDismiss: true }), 'dismiss');
  assert.match(app, /statusHistoryFocused:\s*issueRelatedUi\.isStatusHistoryFocused\(document\.activeElement\)/);
  assert.match(app, /case 'collapse-status-history':\s*issueRelatedUi\.closeStatusHistory\(\)/);
});

test('g sequences switch between available project features', () => {
  const project = { hasProject: true };
  assert.equal(resolve('r', { goPrefixPending: true, canRoadmap: true }), 'roadmap');
  assert.equal(resolve('r', { goPrefixPending: true, canRoadmap: false }), null);
  assert.equal(resolve('r', { goPrefixPending: true, canRoadmap: true, hasWorkspace: true }), 'roadmap');
  assert.match(app, /canRoadmap:[\s\S]*activeUser !== null && activeUser\.role !== 'guest'/);
  assert.equal(resolve('i', { ...project, goPrefixPending: true }), 'issues');
  assert.equal(resolve('o', { ...project, goPrefixPending: true }), 'project-notes');
  assert.equal(resolve('s', { ...project, goPrefixPending: true }), 'project-stats');
  assert.equal(resolve('o', { goPrefixPending: true }), null);
  assert.equal(resolve('c', { ...project, goPrefixPending: true }), 'chat');
  assert.equal(resolve('m', { ...project, goPrefixPending: true }), 'members');
  assert.equal(resolve('a', { goPrefixPending: true, canAdmin: true }), 'workspace-admin');
  assert.equal(resolve('a', { goPrefixPending: true, canAdmin: false }), null);
  assert.match(app, /case 'project-notes': goToProjectNotes\(\); break;/);
  assert.match(app, /case 'project-stats': goToProjectStats\(\); break;/);
});

test('project tab hints include Stats beside Notes', () => {
  assert.match(html, /<em class="keyboard-hint-sublabel">Tabs<\/em><kbd>g<\/kbd> then: <kbd>i<\/kbd> Issues · <kbd>m<\/kbd> Members · <kbd>o<\/kbd> Notes · <kbd>s<\/kbd> Stats · <kbd>c<\/kbd> Chat/);
  assert.match(html, /<dt><kbd>g<\/kbd>, <kbd>o<\/kbd><\/dt><dd>Focus project notes<\/dd>/);
  assert.match(html, /<dt><kbd>g<\/kbd>, <kbd>s<\/kbd><\/dt><dd>Open project statistics<\/dd>/);
});

test('g then w focuses the workspace switcher', () => {
  assert.equal(resolve('w', { goPrefixPending: true, hasWorkspace: true }), 'workspace-switcher');
  assert.equal(resolve('w', { goPrefixPending: true, hasWorkspace: true, canSwitchWorkspace: false }), null);
});

test('navigation hints identify which keys apply to lists and messages without adding a row for g', () => {
  const navigationHints = html.slice(
    html.indexOf('id="keyboard-hints-navigation-label"'),
    html.indexOf('id="project-keyboard-hints"'),
  );

  assert.match(navigationHints, /Lists[\s\S]*<kbd>j<\/kbd>\/<kbd>k<\/kbd>[\s\S]*selected project or issue/);
  assert.match(navigationHints, /Messages[\s\S]*<kbd>j<\/kbd>\/<kbd>k<\/kbd>[\s\S]*message[\s\S]*Focus reply/);
  assert.match(navigationHints, /Go to[\s\S]*<kbd>g<\/kbd>[\s\S]*then/);
  assert.doesNotMatch(html, /id="go-prefix-hint"/);
  assert.doesNotMatch(goPrefixUi, /hint\.hidden|navigationOptions|projectOptions/);
});

test('the AI prompt dialog participates in modal keyboard handling', () => {
  const context = app.slice(app.indexOf('function shortcutContext'), app.indexOf('function clearGoPrefix'));
  assert.match(context, /modalOpen:[\s\S]*issueAiPromptUi\.isOpen\(\)/);
  const dismiss = app.slice(app.indexOf('function dismissCurrentView'), app.indexOf('function focusIssueQuickAddReturnTarget'));
  assert.match(dismiss, /issueAiPromptUi\.isOpen\(\)[\s\S]*issueAiPromptUi\.close\(\)/);
  assert.match(issueAiPromptUi, /issueAiPromptDialog\.addEventListener\('close'/);
  assert.match(app, /commandPaletteUi\.isPaletteOpen\(\) \|\| clientSummaryUi\.dialog\.open \|\| commandPaletteUi\.isShortcutHelpOpen\(\) \|\| issueAiPromptUi\.isOpen\(\)/);
});

test('the pull request dialog participates in Escape and palette modal handling', () => {
  const context = app.slice(app.indexOf('function shortcutContext'), app.indexOf('function clearGoPrefix'));
  assert.match(context, /modalOpen:[\s\S]*issueRelatedUi\.isPullRequestDialogOpen\(\)/);
  const dismiss = app.slice(app.indexOf('function dismissCurrentView'), app.indexOf('function focusIssueQuickAddReturnTarget'));
  assert.match(dismiss, /issueRelatedUi\.isPullRequestDialogOpen\(\)[\s\S]*issueRelatedUi\.closePullRequestDialog\(\)/);
  const modalGuard = app.slice(app.indexOf('function handleKeyboardShortcut'), app.indexOf("document.addEventListener('keydown'"));
  assert.match(modalGuard, /issueRelatedUi\.isPullRequestDialogOpen\(\)/);
  assert.match(app, /if \(issueRelatedUi\.isPullRequestDialogOpen\(\)\) issueRelatedUi\.closePullRequestDialog\(\)/);
});

test('the generated summary dialog participates in modal keyboard handling', () => {
  const context = app.slice(app.indexOf('function shortcutContext'), app.indexOf('function clearGoPrefix'));
  assert.match(context, /modalOpen:[\s\S]*clientSummaryUi\.dialog\.open/);
  const dismiss = app.slice(app.indexOf('function dismissCurrentView'), app.indexOf('function focusIssueQuickAddReturnTarget'));
  assert.match(dismiss, /clientSummaryUi\.dialog\.open[\s\S]*clientSummaryUi\.close\(\)/);
  assert.match(summaryUi, /dialog\.addEventListener\('close'/);
});

test('Escape from a Workspace Admin field returns to its tab bar for section switching', () => {
  const blurHandler = app.slice(app.indexOf('function blurTextInput'), app.indexOf('function executeShortcut'));
  assert.match(blurHandler, /adminView\.contains\(focused\)/);
  assert.match(blurHandler, /workspaceAdminUi\.focusSelectedTab\(\)/);
  assert.match(workspaceAdminUi, /tabs\.addEventListener\('keydown'/);
  assert.match(workspaceAdminUi, /function updatePanelTabIndex\(/);
  assert.match(workspaceAdminUi, /panel\.tabIndex = hasFocusableContent \? -1 : 0/);
  assert.match(html, /Switch between My Work tabs and Inbox filters, project tabs, or sections in Workspace Administration/);
  assert.match(html, /<kbd>Tab<\/kbd><\/dt><dd>Enter the selected tab's section/);
});

test('Inbox tabs use the same arrow and Home/End navigation as other tab bars', () => {
  const tabs = inboxUi.slice(inboxUi.indexOf('function renderInboxTabs'), inboxUi.indexOf('function selectInboxTab'));
  assert.match(tabs, /button\.tabIndex = tab\.id === inboxTab \? 0 : -1/);
  assert.match(inboxUi, /inboxTabsElement\.addEventListener\('keydown'/);
  assert.match(html, /<kbd>Home<\/kbd>\/<kbd>End<\/kbd>[\s\S]*My Work/);
  assert.match(html, /<kbd>←<\/kbd>\/<kbd>→<\/kbd>[\s\S]*My Work tabs and Inbox filters/);
});

test('Escape dismisses the milestone dialog before blurring its focused field', () => {
  assert.equal(resolve('Escape', { modalOpen: true, textInputFocused: true, canDismiss: true }), 'dismiss');
  const context = app.slice(app.indexOf('function shortcutContext'), app.indexOf('function clearGoPrefix'));
  assert.match(context, /modalOpen:[\s\S]*milestoneUi\.deleteConfirmation\.open[\s\S]*milestoneUi\.managerDialog\.open/);
  const dismiss = app.slice(app.indexOf('function dismissCurrentView'), app.indexOf('function handleKeyboardShortcut'));
  assert.ok(dismiss.indexOf('milestoneUi.deleteConfirmation.open') < dismiss.indexOf('milestoneUi.managerDialog.open'));
  const closeHandler = milestoneUi.slice(
    milestoneUi.indexOf("managerDialog.addEventListener('close'"),
    milestoneUi.indexOf('return {', milestoneUi.indexOf("managerDialog.addEventListener('close'")),
  );
  assert.match(closeHandler, /manageButton\.focus\(\)/);
});

test('chat message selection supports navigation, reply, issue creation, and composer focus', () => {
  const chatSelection = { chatMessagesFocused: true, hasSelectedChatMessage: true };
  assert.equal(resolve('j', chatSelection), 'next-chat-message');
  assert.equal(resolve('k', chatSelection), 'previous-chat-message');
  assert.equal(resolve('r', chatSelection), 'reply-to-chat-message');
  assert.equal(resolve('i', chatSelection), 'issue-from-selected-chat-message');
  assert.equal(resolve('Enter', chatSelection), 'focus-chat-composer');
  assert.equal(resolve('r'), null);
  assert.match(app, /chatMessagesFocused:[\s\S]{0,100}target\.closest\('\.chat-message'\)/);
  assert.match(projectChatUi, /item\.addEventListener\('focusin', \(\) => options\.selectMessage\(message\.id, false\)\)/);
  assert.match(projectChatUi, /aria-keyshortcuts', 'j k ArrowUp ArrowDown Home End PageUp PageDown Enter r i'/);
});

test('Lounge messages use the same keyboard traversal and reply shortcuts as project chat', () => {
  const loungeAppend = loungeChatUi.slice(loungeChatUi.indexOf('function appendMessage('), loungeChatUi.indexOf('function updateMessageReplyCount('));
  const shortcutContext = app.slice(app.indexOf('function shortcutContext('), app.indexOf('function clearGoPrefix('));
  const loungeSelection = {
    chatMessagesFocused: true,
    hasSelectedChatMessage: true,
    canCreateIssueFromChatMessage: false,
  };

  assert.equal(resolve('j', loungeSelection), 'next-chat-message');
  assert.equal(resolve('ArrowUp', loungeSelection), 'previous-chat-message');
  assert.equal(resolve('Home', loungeSelection), 'first-chat-message');
  assert.equal(resolve('End', loungeSelection), 'last-chat-message');
  assert.equal(resolve('PageUp', loungeSelection), 'page-up');
  assert.equal(resolve('PageDown', loungeSelection), 'page-down');
  assert.equal(resolve('Enter', loungeSelection), 'focus-chat-composer');
  assert.equal(resolve('r', loungeSelection), 'reply-to-chat-message');
  assert.equal(resolve('i', loungeSelection), null);
  assert.match(loungeAppend, /aria-keyshortcuts', 'j k ArrowUp ArrowDown Home End PageUp PageDown Enter r'/);
  assert.match(loungeAppend, /item\.addEventListener\('focusin', \(\) => options\.selectMessage\(message\.id, false\)\)/);
  assert.match(shortcutContext, /activeChatMessagesById\(\)\.has\(selectedChatMessageId\)/);
  assert.match(app, /function activeChatMessageList\(/);
  assert.match(app, /function activeChatMessagesById\(/);
  assert.match(app, /function focusActiveChatComposer\(/);
});

test('DM messages use the shared message navigation and reply shortcuts', () => {
  const dmAppend = loungeDmUi.slice(loungeDmUi.indexOf('function appendMessage('), loungeDmUi.indexOf('async function fetchMessages('));
  const replyHandler = app.slice(app.indexOf('function replyToSelectedChatMessage('), app.indexOf('function createIssueFromSelectedChatMessage('));
  const dmSelection = { chatMessagesFocused: true, hasSelectedChatMessage: true };

  assert.equal(resolve('j', dmSelection), 'next-chat-message');
  assert.equal(resolve('ArrowUp', dmSelection), 'previous-chat-message');
  assert.equal(resolve('Home', dmSelection), 'first-chat-message');
  assert.equal(resolve('End', dmSelection), 'last-chat-message');
  assert.equal(resolve('PageDown', dmSelection), 'page-down');
  assert.equal(resolve('Enter', dmSelection), 'focus-chat-composer');
  assert.equal(resolve('r', dmSelection), 'reply-to-chat-message');
  assert.match(dmAppend, /aria-keyshortcuts', 'j k ArrowUp ArrowDown Home End PageUp PageDown Enter r'/);
  assert.match(dmAppend, /item\.addEventListener\('focusin', \(\) => options\.selectMessage\(message\.id, false\)\)/);
  assert.match(dmAppend, /reply\.addEventListener\('click', \(\) => \{[\s\S]*?options\.selectMessage\(message\.id, false\)[\s\S]*?setReplyParent\(message\)/);
  assert.match(replyHandler, /if \(loungeDmUi\?\.hasActiveConversation\(\)\) loungeDmUi\.setReplyParent\(message\)/);
  assert.match(loungeDmUi, /setReplyParent\(message: ChatMessage\): void/);
  assert.match(app, /selectMessage: \(id, focus\) => selectChatMessage\(id, focus\)/);
  const dismiss = app.slice(app.indexOf('function dismissCurrentView('), app.indexOf('function focusIssueQuickAddReturnTarget('));
  assert.match(dismiss, /loungeDmUi\?\.hasActiveConversation\(\) \? loungeDmUi\.hasReplyParent\(\)/);
  assert.match(dismiss, /loungeDmUi\.clearReplyParent\(\)/);
});

test('issue discussion messages use the chat navigation, reply, and composer shortcuts', () => {
  const discussionSelection = {
    issueDiscussionMessagesFocused: true,
    hasSelectedIssueDiscussionMessage: true,
    issueDetailVisible: true,
    hasSelectedIssue: true,
  };
  assert.equal(resolve('j', discussionSelection), 'next-issue-discussion-message');
  assert.equal(resolve('ArrowDown', discussionSelection), 'next-issue-discussion-message');
  assert.equal(resolve('k', discussionSelection), 'previous-issue-discussion-message');
  assert.equal(resolve('ArrowUp', discussionSelection), 'previous-issue-discussion-message');
  assert.equal(resolve('Home', discussionSelection), 'first-issue-discussion-message');
  assert.equal(resolve('End', discussionSelection), 'last-issue-discussion-message');
  assert.equal(resolve('PageUp', discussionSelection), 'page-up');
  assert.equal(resolve('PageDown', discussionSelection), 'page-down');
  assert.equal(resolve('Enter', discussionSelection), 'focus-issue-discussion-composer');
  assert.equal(resolve('r', discussionSelection), 'reply-to-issue-discussion-message');
  assert.match(app, /issueDiscussionMessagesFocused:[\s\S]{0,100}issueDiscussionUi\.isMessageTarget\(target\)/);
  assert.match(app, /case 'next-issue-discussion-message': issueDiscussionUi\.moveSelection\(1\)/);
  assert.match(issueDiscussionUi, /function moveIssueDiscussionSelectionByPage\(/);
  assert.match(issueDiscussionUi, /function replyToSelectedIssueDiscussionMessage\(/);
  assert.match(issueDiscussionUi, /item\.addEventListener\('focusin', \(\) => selectIssueDiscussionMessage/);
  const blurHandler = app.slice(app.indexOf('function blurTextInput'), app.indexOf('function executeShortcut'));
  assert.match(blurHandler, /issueDiscussionUi\.isComposer\(focused\)/);
  assert.match(blurHandler, /issueDiscussionUi\.focusSelectedMessageOrLatest\(\)/);
  assert.match(issueDiscussionUi, /focusComposer: \(\) => issueDiscussionInput\.focus\(\)/);
  assert.match(html, /id="issue-discussion-heading"[^>]*tabindex="-1"/);
});

test('Enter sends chat unless Shift is held or an IME composition is active', () => {
  assert.equal(shouldSendChatOnEnter('Enter', false, false), true);
  assert.equal(shouldSendChatOnEnter('Enter', true, false), false);
  assert.equal(shouldSendChatOnEnter('Enter', false, true), false);
  assert.equal(shouldSendChatOnEnter('a', false, false), false);
});

test('command palette, shortcut help, and contextual hints are present in the workspace UI', () => {
  for (const id of ['command-palette', 'command-search', 'command-results', 'shortcut-help', 'keyboard-hints', 'project-keyboard-hints', 'inbox-view']) {
    assert.ok(html.includes(`id="${id}"`), `${id} is present`);
  }
  assert.match(html, /Delete[\s\S]*Delete a milestone from Project milestones/);
  assert.equal((html.match(/<dt><kbd>Esc<\/kbd><\/dt>/g) ?? []).length, 1, 'Escape guidance has one authoritative entry');
  assert.doesNotMatch(html, /Move through selected chat messages/);
  assert.match(html, /<kbd>g<\/kbd> then <kbd>a<\/kbd> Administration \(admins\)/);
  assert.match(workspacePickerUi, /workspaceSwitcher\.disabled = workspaces\.length < 2/);
  assert.match(workspacePickerUi, /function open\(proposedWorkspaceId\?: number\)[\s\S]{0,120}workspaces\.length < 2/);
  const commands = paletteCommands;
  assert.ok(commands.indexOf("label: 'Workspace admin'") < commands.indexOf('if (context.activeProject !== null)'), 'workspace admin command is available outside projects');
  assert.match(commands, /if \(context\.activeWorkspaces\.length > 1\)/);
});
