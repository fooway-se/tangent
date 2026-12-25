import type { ChatMessage } from './types.js';

export function renderChatReplyCount(
  doc: Document,
  list: HTMLElement | null,
  messages: Iterable<ChatMessage>,
  message: ChatMessage,
  focusMessageById: (id: number) => Promise<void>,
  confirmedOnly = false,
): void {
  const item = list?.querySelector<HTMLElement>(`.chat-message[data-message-id="${message.id}"]`);
  if (!item) return;
  const replies = Array.from(messages).filter((candidate) =>
    candidate.parent_id === message.id && (!confirmedOnly || candidate.id > 0),
  );
  const replyCount = Math.max(message.reply_count ?? 0, replies.length);
  const loadedFirstReplyId = replies.reduce<number | null>((firstId, reply) =>
    firstId === null || reply.id < firstId ? reply.id : firstId, null);
  const firstReplyId = message.first_reply_id === null || message.first_reply_id === undefined
    ? loadedFirstReplyId
    : loadedFirstReplyId === null ? message.first_reply_id : Math.min(message.first_reply_id, loadedFirstReplyId);
  message.reply_count = replyCount;
  message.first_reply_id = firstReplyId;
  const existing = item.querySelector<HTMLButtonElement>('.chat-message-reply-count');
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
      const firstReplyId = Number(button.dataset.firstReplyId);
      if (Number.isSafeInteger(firstReplyId)) void focusMessageById(firstReplyId);
    });
    item.append(button);
  }
}
