import type { Issue, Milestone } from './types.js';

export interface IssueDetailViewElements {
  issueDetailTitle: HTMLElement;
  issueDetailType: HTMLElement;
  issueDetailPriority: HTMLElement;
  issueDetailDueDate: HTMLElement;
  issueDetailAssignee: HTMLElement;
  issueDetailMilestone: HTMLElement;
  issueDetailOngoingRow: HTMLElement;
  issueDetailBlockedRow: HTMLElement;
  issueDetailBlockingState: HTMLElement;
  issueDetailSharing: HTMLElement;
  issueDetailApproval: HTMLElement;
  issueDetailDescription: HTMLElement;
  issueDetailContext: HTMLElement;
  issueDetailContextSection: HTMLElement;
  issueDetailExpectedOutcome: HTMLElement;
  issueDetailExpectedOutcomeSection: HTMLElement;
  issueDetailAcceptanceCriteria: HTMLElement;
  issueDetailAcceptanceCriteriaSection: HTMLElement;
  issueDetailBrief: HTMLElement;
  issueDetailStatusLabel: HTMLElement;
  issueDetailStatus: HTMLElement;
  issueSourceLink: HTMLElement;
}

export interface IssueDetailViewOptions {
  elements: IssueDetailViewElements;
  getSelectedIssue: () => Issue | null;
  getMilestones: () => Milestone[];
  issueStatusLabel: (status: Issue['status']) => string;
  issueTypeLabel: (type: Issue['type']) => string;
  issuePriorityLabel: (priority: Issue['priority']) => string;
  isIssueOverdue: (issue: Issue) => boolean;
  formatIssueDueDate: (dueDate: string) => string;
  issueAssigneeLabel: (assigneeId: number | null) => string;
  renderPullRequests: () => void;
}

export function initIssueDetailView(options: IssueDetailViewOptions): {
  renderDetail: () => void;
} {

  function renderDetail(): void {
    const issue = options.getSelectedIssue();
    if (issue === null) return;
    const elements = options.elements;
    elements.issueDetailTitle.textContent = issue.title;
    elements.issueDetailType.textContent = options.issueTypeLabel(issue.type);
    elements.issueDetailPriority.textContent = options.issuePriorityLabel(issue.priority);
    const overdue = options.isIssueOverdue(issue);
    elements.issueDetailDueDate.textContent = issue.due_date === null
      ? 'None'
      : `${overdue ? 'Overdue · ' : ''}${options.formatIssueDueDate(issue.due_date)}`;
    elements.issueDetailDueDate.classList.toggle('is-overdue', overdue);
    elements.issueDetailAssignee.textContent = options.issueAssigneeLabel(issue.assignee_id);
    elements.issueDetailMilestone.textContent = options.getMilestones().find((milestone) => milestone.id === issue.milestone_id)?.name ?? 'None';
    elements.issueDetailOngoingRow.hidden = !issue.is_ongoing;
    elements.issueDetailBlockedRow.hidden = issue.is_blocked !== true;
    elements.issueDetailBlockingState.textContent = issue.blocking_reason?.trim() || 'Blocked';
    elements.issueDetailSharing.textContent = issue.is_shared ? 'Shared' : 'Internal only';
    elements.issueDetailApproval.textContent = issue.approved_at !== null
      ? 'Approved'
      : issue.approval_requested_at !== null
        ? 'Requested'
        : 'Not requested';
    elements.issueDetailDescription.textContent = issue.description || 'No description yet.';
    elements.issueDetailDescription.classList.toggle('is-empty', issue.description === '');
    elements.issueDetailContext.textContent = issue.context;
    elements.issueDetailExpectedOutcome.textContent = issue.expected_outcome;
    elements.issueDetailAcceptanceCriteria.textContent = issue.acceptance_criteria;
    elements.issueDetailContextSection.hidden = issue.context === '';
    elements.issueDetailExpectedOutcomeSection.hidden = issue.expected_outcome === '';
    elements.issueDetailAcceptanceCriteriaSection.hidden = issue.acceptance_criteria === '';
    elements.issueDetailBrief.hidden = issue.context === ''
      && issue.expected_outcome === ''
      && issue.acceptance_criteria === '';
    elements.issueDetailStatusLabel.textContent = options.issueStatusLabel(issue.status);
    elements.issueDetailStatus.setAttribute(
      'aria-label',
      `Change status for ${issue.title}. Current status: ${options.issueStatusLabel(issue.status)}.`,
    );
    elements.issueSourceLink.hidden = issue.source_message_id === null;
    if (issue.source_message_id !== null) {
      elements.issueSourceLink.dataset.messageId = String(issue.source_message_id);
    } else {
      delete elements.issueSourceLink.dataset.messageId;
    }
    options.renderPullRequests();
  }

  return { renderDetail };
}
