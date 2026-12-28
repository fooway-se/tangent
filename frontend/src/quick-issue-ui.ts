import { parseQuickIssueInput } from './quick-issue.js';
import type { ChatMessage, Member, Milestone } from './types.js';

export interface QuickIssueUiElements {
  form: HTMLFormElement;
  title: HTMLInputElement;
  description: HTMLTextAreaElement;
  type: HTMLSelectElement;
  priority: HTMLSelectElement;
  dueDate: HTMLInputElement;
  assignee: HTMLSelectElement;
  milestone: HTMLSelectElement;
  ongoing: HTMLInputElement;
  shared: HTMLInputElement;
  approval: HTMLInputElement;
  cancelButton: HTMLButtonElement;
  descriptionDetails: HTMLDetailsElement;
  issueTabButton: HTMLButtonElement;
  projectView: HTMLElement;
  projectChatColumn: HTMLElement;
}

export interface QuickIssueUiOptions {
  elements: QuickIssueUiElements;
  getProjectId: () => number | null;
  getMembers: () => readonly Member[];
  getMilestones: () => readonly Milestone[];
  createIssue: (projectId: number, input: Record<string, unknown>) => Promise<void>;
  loadIssues: (projectId: number) => Promise<void>;
  report: (message: string, isError?: boolean) => void;
  onOpen: () => void;
  resumeDeferred: () => void;
  isProjectViewVisible: () => boolean;
  getActiveElement: () => HTMLElement | null;
  schedule: (callback: () => void) => void;
  submitFormOnEnter: (event: KeyboardEvent, form: HTMLFormElement) => void;
}

export interface QuickIssueUiController {
  open: () => void;
  beginFromChat: (message: Pick<ChatMessage, 'id' | 'body'>, projectId: number, trigger: HTMLElement) => boolean;
  submit: (values: FormData) => Promise<void>;
  cancel: () => void;
  clear: () => void;
  resetForProject: (projectId: number) => void;
  hasDraft: () => boolean;
  isActive: () => boolean;
  shouldDismissOnEscape: () => boolean;
  onTextInputBlur: () => void;
  handleFocusIn: (previousTarget: EventTarget | null) => void;
  handleFocusOut: (nextTarget: EventTarget | null) => void;
}

export function initQuickIssueUi(options: QuickIssueUiOptions): QuickIssueUiController {
  const { elements } = options;
  let sourceMessageId: number | null = null;
  let sourceProjectId: number | null = null;
  let returnFocus: HTMLElement | null = null;
  let escapePending = false;
  let active = false;
  let draftRevision = 0;

  function setActive(nextActive: boolean): void {
    active = nextActive;
    elements.form.classList.toggle('is-active', active);
    elements.cancelButton.hidden = !active;
  }

  function updateApproval(): void {
    elements.approval.disabled = !elements.shared.checked;
    if (elements.approval.disabled) elements.approval.checked = false;
  }

  function updateOngoingMilestone(): void {
    if (elements.ongoing.checked) elements.milestone.value = '';
    elements.milestone.disabled = elements.ongoing.checked;
  }

  function hasDraft(): boolean {
    return elements.title.value.trim() !== ''
      || elements.description.value.trim() !== ''
      || elements.type.value !== 'task'
      || elements.priority.value !== 'medium'
      || elements.dueDate.value !== ''
      || elements.assignee.value !== ''
      || elements.milestone.value !== ''
      || elements.ongoing.checked
      || elements.shared.checked
      || elements.approval.checked;
  }

  function isInsideForm(target: EventTarget | null): boolean {
    return target !== null && typeof target === 'object' && 'nodeType' in target
      && elements.form.contains(target as Node);
  }

  function focusReturnTarget(): void {
    const target = returnFocus;
    const dialog = target?.closest('dialog') ?? null;
    if (target !== null && (elements.projectView.contains(target) || elements.projectChatColumn.contains(target))
      && target.isConnected && target.closest('[hidden]') === null
      && (dialog === null || dialog.open)) {
      target.focus();
    } else {
      elements.issueTabButton.focus();
    }
  }

  function handleFocusIn(previousTarget: EventTarget | null): void {
    if (previousTarget !== null && typeof previousTarget === 'object' && 'focus' in previousTarget
      && !isInsideForm(previousTarget)) {
      returnFocus = previousTarget as HTMLElement;
    } else if (returnFocus === null) {
      returnFocus = elements.issueTabButton;
    }
    escapePending = false;
    setActive(true);
  }

  function handleFocusOut(nextTarget: EventTarget | null): void {
    if (isInsideForm(nextTarget)) return;
    options.schedule(() => {
      if (isInsideForm(options.getActiveElement()) || hasDraft()) return;
      elements.descriptionDetails.open = false;
      escapePending = false;
      setActive(false);
    });
  }

  function clearDraft(restoreFocus: boolean): void {
    elements.form.reset();
    updateOngoingMilestone();
    elements.title.setCustomValidity('');
    sourceMessageId = null;
    sourceProjectId = null;
    draftRevision += 1;
    elements.descriptionDetails.open = false;
    escapePending = false;
    setActive(false);
    updateApproval();
    if (restoreFocus) focusReturnTarget();
    returnFocus = null;
  }

  async function submit(values: FormData): Promise<void> {
    const projectId = options.getProjectId();
    if (projectId === null) return;
    const submittedDraftRevision = draftRevision;

    const parsedIssue = parseQuickIssueInput(String(values.get('title') ?? ''), options.getMembers(), options.getMilestones());
    if (parsedIssue.title === '') {
      elements.title.setCustomValidity('Enter an issue title before the optional fields.');
      elements.title.reportValidity();
      return;
    }

    elements.title.setCustomValidity('');
    const assigneeValue = values.get('assignee_id');
    const milestoneValue = values.get('milestone_id');
    const dueDateValue = values.get('due_date');
    const issueInput: Record<string, unknown> = {
      title: parsedIssue.title,
      description: values.get('description'),
      type: parsedIssue.type ?? values.get('type'),
      priority: parsedIssue.priority ?? values.get('priority'),
      due_date: parsedIssue.dueDate ?? (typeof dueDateValue === 'string' && dueDateValue !== '' ? dueDateValue : null),
      assignee_id: parsedIssue.assigneeId
        ?? (typeof assigneeValue === 'string' && assigneeValue !== '' ? Number(assigneeValue) : null),
    };
    if (elements.ongoing.checked) {
      issueInput.is_ongoing = true;
      issueInput.milestone_id = null;
    } else if (parsedIssue.milestoneId !== undefined) issueInput.milestone_id = parsedIssue.milestoneId;
    else if (typeof milestoneValue === 'string' && milestoneValue !== '') issueInput.milestone_id = Number(milestoneValue);
    if (elements.shared.checked) issueInput.is_shared = true;
    if (elements.approval.checked) issueInput.approval_requested = true;
    if (sourceMessageId !== null) issueInput.source_message_id = sourceMessageId;

    try {
      await options.createIssue(projectId, issueInput);
      if (draftRevision !== submittedDraftRevision) {
        options.report('Issue created.');
        await options.loadIssues(projectId);
        return;
      }
      elements.form.reset();
      updateOngoingMilestone();
      elements.title.setCustomValidity('');
      sourceMessageId = null;
      sourceProjectId = null;
      draftRevision += 1;
      returnFocus = elements.issueTabButton;
      elements.descriptionDetails.open = false;
      escapePending = false;
      updateApproval();
      options.report('Issue created.');
      await options.loadIssues(projectId);
      if (options.getProjectId() === projectId && options.isProjectViewVisible()) elements.title.focus();
    } catch (error) {
      if (options.getProjectId() === projectId) elements.title.focus();
      options.report(error instanceof Error ? error.message : 'Could not create the issue.', true);
    }
  }

  function open(): void {
    elements.title.focus();
  }

  function beginFromChat(message: Pick<ChatMessage, 'id' | 'body'>, projectId: number, trigger: HTMLElement): boolean {
    if (options.getProjectId() !== projectId) return false;
    if (sourceMessageId === message.id && sourceProjectId === projectId) {
      elements.title.focus();
      return true;
    }
    if (hasDraft()) {
      options.report('Finish or cancel the current issue draft first.');
      elements.title.focus();
      return false;
    }

    draftRevision += 1;
    elements.form.reset();
    updateOngoingMilestone();
    sourceMessageId = message.id;
    sourceProjectId = projectId;
    returnFocus = trigger;
    elements.title.value = Array.from(message.body).slice(0, 200).join('');
    elements.descriptionDetails.open = false;
    escapePending = false;
    updateApproval();
    options.onOpen();
    setActive(true);
    elements.title.focus();
    elements.title.setSelectionRange(elements.title.value.length, elements.title.value.length);
    return true;
  }

  function cancel(): void {
    clearDraft(true);
    options.resumeDeferred();
  }

  function clear(): void {
    clearDraft(false);
  }

  function resetForProject(projectId: number): void {
    if (sourceProjectId === null || sourceProjectId === projectId) return;
    clearDraft(false);
  }

  function onTextInputBlur(): void {
    if (hasDraft()) {
      escapePending = true;
    } else {
      escapePending = false;
      elements.descriptionDetails.open = false;
      setActive(false);
      focusReturnTarget();
    }
  }

  elements.form.addEventListener('focusin', (event) => handleFocusIn(event.relatedTarget));
  elements.form.addEventListener('focusout', (event) => handleFocusOut(event.relatedTarget));
  elements.form.addEventListener('submit', (event) => {
    event.preventDefault();
    void submit(new FormData(elements.form));
  });
  elements.descriptionDetails.addEventListener('toggle', () => {
    if (elements.descriptionDetails.open) setActive(true);
  });
  elements.cancelButton.addEventListener('click', cancel);
  elements.shared.addEventListener('change', updateApproval);
  elements.ongoing.addEventListener('change', updateOngoingMilestone);
  elements.title.addEventListener('input', () => elements.title.setCustomValidity(''));
  elements.description.addEventListener('keydown', (event) => options.submitFormOnEnter(event, elements.form));

  return {
    open,
    beginFromChat,
    submit,
    cancel,
    clear,
    resetForProject,
    hasDraft,
    isActive: () => active,
    shouldDismissOnEscape: () => escapePending || active,
    onTextInputBlur,
    handleFocusIn,
    handleFocusOut,
  };
}
