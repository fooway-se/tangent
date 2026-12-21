import {
  filterIssues,
  filterIssuesByMilestoneArchive,
  groupIssues,
  groupIssuesByMilestone,
  milestoneProgress,
  projectProgress,
  sortIssues,
  type IssueBoardScope,
  type IssueSortOrder,
} from './issue-board.js';
import type { IssueBoardUiController } from './issue-board-ui.js';
import type { Issue, IssueGrouping, Milestone } from './types.js';

export interface IssueBoardViewOptions {
  issues: () => Issue[];
  milestones: () => Milestone[];
  scope: () => IssueBoardScope;
  order: () => IssueSortOrder;
  grouping: () => IssueGrouping;
  filter: () => string;
  isMobile: () => boolean;
  isLoading?: () => boolean;
  hasLoadError?: () => boolean;
  issueAssigneeLabel: (assigneeId: number | null) => string;
  issueProgress: HTMLProgressElement;
  issueProgressHeading: HTMLElement;
  issueProgressLabel: HTMLElement;
  historyMilestoneProgress: HTMLElement;
  issueCountSummary: HTMLElement;
  emptyIssues: HTMLElement;
  getSelectedBulkMoveIssueIds: () => Set<number>;
  getSelectedBulkAssignIssueIds: () => Set<number>;
  setVisibleBulkAssignIssueIds: (issueIds: Set<number>) => void;
  clearBulkMoveSelection: () => void;
  syncBulkAssignControls: () => void;
  issueBoardUi: Pick<IssueBoardUiController, 'render'>;
  setTextContentIfChanged: (element: HTMLElement, value: string) => void;
}

export function initIssueBoardView(options: IssueBoardViewOptions): { render: () => void } {
  function renderHistoryMilestoneProgress(milestones: Milestone[], issues: Issue[]): void {
    const items = milestones
      .filter((milestone) => milestone.archived_at !== null)
      .flatMap((milestone) => {
        const milestoneIssues = issues.filter((issue) => issue.milestone_id === milestone.id && !issue.is_ongoing);
        if (milestoneIssues.length === 0) return [];
        const progress = milestoneProgress(milestoneIssues);
        const completion = progress.active > 0
          ? `${progress.done} of ${progress.active} issues done`
          : `${progress.cancelled} cancelled`;
        const item = document.createElement('li');
        item.className = 'issue-progress-history-item';
        item.textContent = `${milestone.name} · Archived ${milestone.archived_at!.slice(0, 10)} · ${completion}`;
        return [item];
      });
    options.historyMilestoneProgress.replaceChildren(...items);
  }

  function renderMilestoneIssueBoard(visibleIssues: Issue[]): void {
    const milestones = options.milestones();
    const hasActiveMilestones = milestones.some((milestone) => milestone.archived_at === null);
    if (!hasActiveMilestones) options.clearBulkMoveSelection();
    const visibleUnassignedIssueIds = new Set(visibleIssues
      .filter((issue) => issue.milestone_id === null && !issue.is_ongoing)
      .map((issue) => issue.id));
    const selectedBulkMoveIssueIds = options.getSelectedBulkMoveIssueIds();
    for (const issueId of selectedBulkMoveIssueIds) {
      if (!visibleUnassignedIssueIds.has(issueId)) selectedBulkMoveIssueIds.delete(issueId);
    }
    options.issueBoardUi.render(groupIssuesByMilestone(visibleIssues, milestones).map((group) => ({
      key: group.isOngoing ? 'milestone:ongoing' : `milestone:${group.milestoneId ?? 'none'}`,
      name: group.dueDate === null ? group.name : `${group.name} · due ${group.dueDate}`,
      className: 'issue-group milestone-issue-group',
      issues: group.issues,
      isOngoing: group.isOngoing,
      allowBulkMove: group.milestoneId === null && group.isOngoing !== true && hasActiveMilestones,
      openByDefault: options.scope() !== 'history',
    })));
  }

  function renderNextUpIssueBoard(visibleIssues: Issue[], allOpenIssues: Issue[]): void {
    const milestones = options.milestones();
    const groups = groupIssuesByMilestone(visibleIssues, milestones).map((group) => {
      const allGroupIssues = allOpenIssues.filter((issue) => group.isOngoing
        ? issue.is_ongoing
        : !issue.is_ongoing && issue.milestone_id === group.milestoneId);
      const reorderByIssueId = new Map<number, { canMoveEarlier?: boolean; canMoveLater?: boolean; showMilestoneTag?: boolean }>();
      for (const issue of group.isOngoing ? [] : group.issues) {
        const index = allGroupIssues.findIndex((candidate) => candidate.id === issue.id);
        reorderByIssueId.set(issue.id, {
          canMoveEarlier: index > 0,
          canMoveLater: index >= 0 && index < allGroupIssues.length - 1,
          showMilestoneTag: false,
        });
      }
      return {
        key: group.isOngoing ? 'milestone:ongoing' : `milestone:${group.milestoneId ?? 'none'}`,
        name: group.dueDate === null ? group.name : `${group.name} · due ${group.dueDate}`,
        className: 'issue-group milestone-issue-group',
        issues: group.issues,
        reorderByIssueId,
        isOngoing: group.isOngoing,
      };
    });
    options.issueBoardUi.render(groups);
  }

  function render(): void {
    const projectIssues = options.issues();
    const milestones = options.milestones();
    const scope = options.scope();
    const order = options.order();
    const boardIssues = filterIssuesByMilestoneArchive(projectIssues, milestones, scope);
    const projectIssueProgress = projectProgress(boardIssues);
    const showingHistory = scope === 'history';
    options.setTextContentIfChanged(options.issueProgressHeading, showingHistory ? 'History status' : 'Project status');
    options.issueProgress.hidden = showingHistory;
    options.issueProgressLabel.hidden = showingHistory;
    options.historyMilestoneProgress.hidden = !showingHistory;
    if (showingHistory) renderHistoryMilestoneProgress(milestones, boardIssues);
    else options.historyMilestoneProgress.replaceChildren();
    options.issueProgress.max = Math.max(projectIssueProgress.total, 1);
    options.issueProgress.value = projectIssueProgress.done;
    options.issueProgress.classList.toggle('is-complete', projectIssueProgress.complete);
    const progressUnit = scope === 'history'
      ? 'archived issues'
      : projectIssueProgress.ongoing > 0
      ? 'planned issues'
      : projectIssueProgress.cancelled > 0 ? 'non-cancelled issues' : 'issues';
    const progressExtras = [
      projectIssueProgress.ongoing > 0 ? `${projectIssueProgress.ongoing} ongoing` : '',
      projectIssueProgress.cancelled > 0 ? `${projectIssueProgress.cancelled} cancelled` : '',
    ].filter(Boolean);
    options.setTextContentIfChanged(options.issueProgressLabel,
      `${projectIssueProgress.done} of ${projectIssueProgress.total} ${progressUnit} done${progressExtras.length > 0 ? ` · ${progressExtras.join(' · ')}` : ''}`);

    const total = boardIssues.length;
    const completed = boardIssues.filter((issue) => issue.status === 'done').length;
    const cancelled = boardIssues.filter((issue) => issue.status === 'cancelled').length;
    const ongoing = boardIssues.filter((issue) => issue.is_ongoing && issue.status !== 'cancelled').length;
    const open = total - completed - cancelled - ongoing;
    options.setTextContentIfChanged(options.issueCountSummary, scope === 'history'
      ? `${total} ${total === 1 ? 'issue' : 'issues'} in History`
      : [
        `${open} open`,
        `${completed} done`,
        ongoing > 0 ? `${ongoing} ongoing` : '',
        cancelled > 0 ? `${cancelled} cancelled` : '',
      ].filter(Boolean).join(' · '));

    const searchableIssues = boardIssues.map((issue) => ({
      ...issue,
      assignee_name: options.issueAssigneeLabel(issue.assignee_id),
      milestone_name: milestones.find((milestone) => milestone.id === issue.milestone_id)?.name ?? null,
      milestone_due_date: milestones.find((milestone) => milestone.id === issue.milestone_id)?.due_date ?? null,
    }));
    const ordered = sortIssues(searchableIssues, order);
    const nextUpMode = scope === 'active' && order === 'next_up';
    const workQueue = nextUpMode ? ordered.filter((issue) => ['backlog', 'todo', 'doing', 'testing'].includes(issue.status)) : ordered;
    const visible = filterIssues(workQueue, options.filter());
    const visibleBulkAssignIssueIds = new Set(visible.map((issue) => issue.id));
    options.setVisibleBulkAssignIssueIds(visibleBulkAssignIssueIds);
    const selectedBulkAssignIssueIds = options.getSelectedBulkAssignIssueIds();
    for (const issueId of selectedBulkAssignIssueIds) {
      if (!visibleBulkAssignIssueIds.has(issueId)) selectedBulkAssignIssueIds.delete(issueId);
    }
    options.syncBulkAssignControls();
    const loading = options.isLoading?.() === true;
    options.emptyIssues.hidden = visible.length > 0 && !loading;
    let emptyMessage: string;
    if (loading) emptyMessage = 'Loading issues…';
    else if (options.hasLoadError?.() === true) emptyMessage = 'Could not load issues.';
    else if (nextUpMode && workQueue.length === 0) emptyMessage = 'No open issues to work on next.';
    else if (total !== 0) emptyMessage = 'No issues match that filter.';
    else if (scope === 'history') {
      emptyMessage = 'No archived milestone issues. Archive a milestone to move its issues into History.';
    } else if (projectIssues.length > 0) {
      emptyMessage = 'No issues in Current work. View History or create a new issue.';
    } else {
      emptyMessage = 'No issues yet. Create the first one.';
    }
    options.setTextContentIfChanged(options.emptyIssues, emptyMessage);


    if (nextUpMode) {
      renderNextUpIssueBoard(visible, workQueue);
      return;
    }
    if (options.grouping() === 'milestone') {
      renderMilestoneIssueBoard(visible);
      return;
    }
    const isMobile = options.isMobile();
    options.issueBoardUi.render(groupIssues(visible).map((group) => ({
      key: `status:${group.status}`,
      name: group.status,
      className: 'issue-group',
      issues: group.issues,
      openByDefault: !isMobile && group.status !== 'backlog' && group.status !== 'done' && group.status !== 'cancelled',
    })));
  }

  return { render };
}
