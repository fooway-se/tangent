import {
  filterMentionMembers, findMentionQuery, mentionEmptyMessage, nextMentionSelectionIndex, replaceMentionQuery,
  type MentionMember, type MentionQuery,
} from './chat-mentions.js';

export function handleMentionKeydown<T extends MentionMember>(
  event: KeyboardEvent,
  input: HTMLTextAreaElement,
  list: HTMLDivElement,
  matches: readonly T[],
  selectedIndex: number,
  setSelectedIndex: (index: number) => void,
  selectMember: (member: T) => void,
  dismiss: () => void,
): boolean {
  if (list.hidden) return false;
  if (event.key === 'Escape') {
    event.preventDefault();
    event.stopPropagation();
    dismiss();
    return true;
  }
  if (matches.length === 0) return false;
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault();
    event.stopPropagation();
    const nextIndex = nextMentionSelectionIndex(selectedIndex, event.key === 'ArrowDown' ? 1 : -1, matches.length);
    setSelectedIndex(nextIndex);
    const options = Array.from(list.querySelectorAll<HTMLButtonElement>('[role="option"]'));
    options.forEach((option, index) => option.setAttribute('aria-selected', String(index === nextIndex)));
    const selected = options[nextIndex];
    if (selected !== undefined) {
      input.setAttribute('aria-activedescendant', selected.id);
      selected.scrollIntoView({ block: 'nearest' });
    }
    return true;
  }
  if ((event.key === 'Enter' && !event.shiftKey && !event.isComposing) || event.key === 'Tab') {
    const member = matches[selectedIndex];
    if (member === undefined) return false;
    event.preventDefault();
    event.stopPropagation();
    selectMember(member);
    return true;
  }
  return false;
}

export function initChatMentionsUi(options: {
  doc: Document;
  input: HTMLTextAreaElement;
  list: HTMLDivElement;
  getMembers: () => readonly MentionMember[];
  getUserId: () => number | null;
  optionPrefix: string;
  scope: 'project' | 'workspace';
  signal?: AbortSignal;
}) {
  const { doc, input, list, getMembers, getUserId, optionPrefix, scope, signal } = options;
  let activeQuery: MentionQuery | null = null;
  let matches: MentionMember[] = [];
  let selectedIndex = 0;
  let dismissed = false;

  function updateMentionSuggestions(): void {
    if (dismissed) return;
    const query = findMentionQuery(input.value, input.selectionStart);
    if (query === null) {
      hideMentionSuggestions();
      return;
    }
    const members = getMembers();
    const userId = getUserId();
    const matchingMembers = filterMentionMembers(members, query.query, userId);
    if (matchingMembers.length === 0) {
      activeQuery = query;
      matches = [];
      selectedIndex = 0;
      const empty = doc.createElement('div');
      empty.className = 'chat-mention-empty';
      empty.setAttribute('role', 'option');
      empty.setAttribute('aria-disabled', 'true');
      empty.setAttribute('aria-selected', 'false');
      empty.textContent = mentionEmptyMessage(members, query.query, userId, scope);
      list.replaceChildren(empty);
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      input.removeAttribute('aria-activedescendant');
      return;
    }

    activeQuery = query;
    matches = matchingMembers;
    selectedIndex = Math.min(selectedIndex, matchingMembers.length - 1);
    list.replaceChildren(...matchingMembers.map((member, index) => {
      const option = doc.createElement('button');
      option.type = 'button';
      option.id = `${optionPrefix}-${index}`;
      option.className = 'chat-mention-option';
      option.setAttribute('role', 'option');
      option.setAttribute('aria-selected', String(index === selectedIndex));
      const name = doc.createElement('strong');
      name.textContent = member.name;
      const email = doc.createElement('span');
      email.textContent = member.email;
      option.append(name, email);
      option.addEventListener('mousedown', (event) => event.preventDefault());
      option.addEventListener('click', () => selectMention(member));
      return option;
    }));
    list.hidden = false;
    input.setAttribute('aria-expanded', 'true');
    input.setAttribute('aria-activedescendant', `${optionPrefix}-${selectedIndex}`);
  }

  function hideMentionSuggestions(): void {
    activeQuery = null;
    matches = [];
    selectedIndex = 0;
    list.hidden = true;
    list.replaceChildren();
    input.setAttribute('aria-expanded', 'false');
    input.removeAttribute('aria-activedescendant');
  }

  function selectMention(member: MentionMember): void {
    if (activeQuery === null) return;
    const insertion = replaceMentionQuery(input.value, activeQuery, member.name);
    input.value = insertion.value;
    input.setSelectionRange(insertion.cursor, insertion.cursor);
    dismissed = true;
    hideMentionSuggestions();
    input.focus();
  }

  function onKeydown(event: KeyboardEvent): boolean {
    return handleMentionKeydown(
      event,
      input,
      list,
      matches,
      selectedIndex,
      (index) => { selectedIndex = index; },
      selectMention,
      () => {
        dismissed = true;
        hideMentionSuggestions();
      },
    );
  }

  input.addEventListener('input', () => {
    dismissed = false;
    updateMentionSuggestions();
  }, { signal });
  input.addEventListener('click', updateMentionSuggestions, { signal });
  input.addEventListener('select', updateMentionSuggestions, { signal });
  input.addEventListener('keyup', updateMentionSuggestions, { signal });
  input.addEventListener('blur', hideMentionSuggestions, { signal });

  return {
    onKeydown,
    reset() {
      dismissed = false;
      hideMentionSuggestions();
    },
  };
}
