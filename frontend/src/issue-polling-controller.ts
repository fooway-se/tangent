import type { ConditionalIssueList, Issue } from './types.js';
import { bindRealtimePolling, shouldUsePolling } from './realtime-polling.js';
import type { RealtimeUpdates } from './realtime-transport.js';
import { diffIssueCollections, nextIssuePollDelay } from './issue-polling.js';

export interface IssuePollingControllerOptions {
  getProjectId: () => number | null;
  isPollingActive: (projectId: number) => boolean;
  isDocumentHidden: () => boolean;
  issueUpdatesAreDeferred: () => boolean;
  getIssues: () => Issue[];
  setIssues: (issues: Issue[]) => void;
  getSelectedIssue: () => Issue | null;
  setSelectedIssue: (issue: Issue | null) => void;
  isIssueDetailVisible: () => boolean;
  onIssueRemovedFromDetail: () => void;
  fetchConditionalIssueList: (projectId: number, etag: string | null) => Promise<ConditionalIssueList>;
  renderIssueDetail: () => void;
  loadStatusHistory: (issueId: number) => void | Promise<void>;
  loadPullRequests?: (issueId: number) => void | Promise<void>;
  renderBoard: () => void;
  onError: (error: unknown) => boolean;
  setTimeout: (callback: () => void, delay: number) => number;
  clearTimeout: (timer: number) => void;
  realtime?: RealtimeUpdates;
}

export function initIssuePollingController(options: IssuePollingControllerOptions): {
  pause: () => void;
  stop: (resetState?: boolean) => void;
  resumeDeferred: () => void;
  isActive: (projectId: number) => boolean;
  schedule: (delay?: number) => void;
  poll: (projectId: number) => Promise<void>;
  getDelay: () => number;
  resetDelay: () => void;
  seedActiveEtag: (etag: string | null) => void;
  clearDeferredChanges: () => void;
  hasDeferredChanges: () => boolean;
  dispose: () => void;
} {
  let timer: number | null = null;
  let delay = 1000;
  let activeEtag: string | null = null;
  let hasDeferredChanges = false;
  let inFlightProjectId: number | null = null;
  let requestVersion = 0;

  function pause(): void {
    if (timer !== null) options.clearTimeout(timer);
    timer = null;
    requestVersion += 1;
    inFlightProjectId = null;
  }

  function stop(resetState = true): void {
    pause();
    if (!resetState) return;
    delay = 1000;
    activeEtag = null;
    hasDeferredChanges = false;
  }

  function schedule(nextDelay = delay): void {
    const projectId = options.getProjectId();
    if (projectId === null || !options.isPollingActive(projectId)) {
      pause();
      return;
    }
    if (!shouldUsePolling(options.realtime)) {
      pause();
      return;
    }
    if (timer !== null) options.clearTimeout(timer);
    timer = options.setTimeout(() => {
      timer = null;
      void poll(projectId);
    }, nextDelay);
  }

  function resumeDeferred(): void {
    const projectId = options.getProjectId();
    if (hasDeferredChanges && projectId !== null && options.isPollingActive(projectId)
      && !options.issueUpdatesAreDeferred()) {
      delay = 1000;
      schedule(0);
    }
  }

  async function poll(projectId: number): Promise<void> {
    if (!options.isPollingActive(projectId)) return;
    if (inFlightProjectId === projectId) return;
    if (options.isDocumentHidden()) {
      delay = nextIssuePollDelay(delay, false, true);
      schedule(delay);
      return;
    }

    const deferUpdatesAtStart = options.issueUpdatesAreDeferred();
    const forceDeferredRefresh = hasDeferredChanges && !deferUpdatesAtStart;
    const currentActiveEtag = forceDeferredRefresh ? null : activeEtag;
    const currentRequestVersion = ++requestVersion;
    inFlightProjectId = projectId;
    let changed = false;
    try {
      const activeResult = await options.fetchConditionalIssueList(projectId, currentActiveEtag);
      if (currentRequestVersion !== requestVersion || !options.isPollingActive(projectId)) return;
      const deferUpdates = deferUpdatesAtStart || options.issueUpdatesAreDeferred();

      const activeDiff = activeResult.issues === null
        ? null
        : diffIssueCollections(options.getIssues(), activeResult.issues);
      changed = activeDiff !== null
        && (activeDiff.added.length > 0 || activeDiff.changed.length > 0 || activeDiff.removed.length > 0);

      activeEtag = activeResult.etag;
      if (deferUpdates && changed) {
        hasDeferredChanges = true;
      } else if (!deferUpdates) {
        if (activeResult.issues !== null) options.setIssues(activeResult.issues);
        hasDeferredChanges = false;
        if (changed) {
          const selectedIssue = options.getSelectedIssue();
          if (selectedIssue !== null) {
            const refreshedSelectedIssue = options.getIssues().find((issue) => issue.id === selectedIssue.id);
            if (refreshedSelectedIssue !== undefined) {
              options.setSelectedIssue(refreshedSelectedIssue);
              if (activeDiff?.added.includes(selectedIssue.id) || activeDiff?.changed.includes(selectedIssue.id)) {
                options.renderIssueDetail();
                if (selectedIssue.status !== refreshedSelectedIssue.status) {
                  void options.loadStatusHistory(selectedIssue.id);
                }
              }
            } else if (options.isIssueDetailVisible()) {
              options.setSelectedIssue(null);
              options.onIssueRemovedFromDetail();
            }
          }
          options.renderBoard();
        }
        const selectedIssue = options.getSelectedIssue();
        if (options.isIssueDetailVisible() && selectedIssue !== null) {
          void options.loadPullRequests?.(selectedIssue.id);
        }
      }
      delay = nextIssuePollDelay(delay, changed && !deferUpdates, false);
    } catch (error) {
      if (options.onError(error)) return;
      delay = nextIssuePollDelay(delay, false, false);
    } finally {
      if (currentRequestVersion === requestVersion) {
        if (inFlightProjectId === projectId) inFlightProjectId = null;
        const readyToApplyDeferredChanges = hasDeferredChanges && !options.issueUpdatesAreDeferred();
        if (readyToApplyDeferredChanges) delay = 1000;
        if (options.isPollingActive(projectId)) schedule(readyToApplyDeferredChanges ? 0 : delay);
      }
    }
  }

  const unbindRealtime = bindRealtimePolling({
    realtime: options.realtime,
    isActive: () => {
      const projectId = options.getProjectId();
      return projectId !== null && options.isPollingActive(projectId);
    },
    pausePolling: pause,
    resumePolling: () => schedule(0),
    refresh: () => {
      const projectId = options.getProjectId();
      if (projectId !== null) void poll(projectId);
    },
  });

  return {
    pause,
    stop,
    resumeDeferred,
    isActive: (projectId) => options.isPollingActive(projectId),
    schedule,
    poll,
    getDelay: () => delay,
    resetDelay: () => { delay = 1000; },
    seedActiveEtag: (etag) => { activeEtag = etag; },
    clearDeferredChanges: () => { hasDeferredChanges = false; },
    hasDeferredChanges: () => hasDeferredChanges,
    dispose: unbindRealtime,
  };
}
