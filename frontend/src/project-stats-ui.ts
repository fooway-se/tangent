export interface ProjectStatsSummary {
  total: number;
  open: number;
  done: number;
  blocked: number;
  overdue: number;
}

export interface ProjectStatsWorkload {
  assignee_id: number | null;
  assignee_name: string;
  backlog: number;
  todo: number;
  doing: number;
  testing: number;
  total: number;
  blocked: number;
  overdue: number;
}

export interface ProjectStatsWeek {
  week_start: string;
  completed_count: number;
}

export interface ProjectStats {
  summary: ProjectStatsSummary;
  workload: ProjectStatsWorkload[];
  completed_by_week: ProjectStatsWeek[];
}

export interface ConditionalProjectStats {
  stats: ProjectStats | null;
  etag: string | null;
}

export interface ProjectStatsUi {
  readonly view: HTMLElement;
  load(projectId: number): Promise<void>;
  reset(): void;
}

const STATUSES = [
  { key: 'backlog', label: 'Backlog' },
  { key: 'todo', label: 'To do' },
  { key: 'doing', label: 'In progress' },
  { key: 'testing', label: 'Testing' },
] as const;

const SUMMARY_ITEMS = [
  { key: 'open', label: 'Open' },
  { key: 'done', label: 'Done' },
  { key: 'blocked', label: 'Blocked' },
  { key: 'overdue', label: 'Overdue' },
] as const;

export function initProjectStatsUi(options: {
  view: HTMLElement;
  getProject: () => { id: number } | null;
  loadStats: (projectId: number, etag: string | null) => Promise<ConditionalProjectStats>;
  onUnauthorized: () => void;
}): ProjectStatsUi {
  const projectStatsStatus = options.view.querySelector<HTMLElement>('#project-stats-status')!;
  const projectStatsSummary = options.view.querySelector<HTMLElement>('#project-stats-summary')!;
  const projectStatsWorkload = options.view.querySelector<HTMLElement>('#project-stats-workload')!;
  const projectStatsCompleted = options.view.querySelector<HTMLElement>('#project-stats-completed')!;
  let requestVersion = 0;
  let loadedProjectId: number | null = null;
  let etag: string | null = null;

  function createElement(tagName: string, className: string, text = ''): HTMLElement {
    const element = document.createElement(tagName);
    element.className = className;
    if (text !== '') element.textContent = text;
    return element;
  }

  function renderSummary(summary: ProjectStatsSummary): void {
    const items = SUMMARY_ITEMS.map(({ key, label }) => {
      const item = createElement('li', `project-stats-summary-item is-${key}`);
      item.append(
        createElement('span', 'project-stats-summary-label', label),
        createElement('strong', 'project-stats-summary-count', String(summary[key])),
      );
      return item;
    });
    projectStatsSummary.replaceChildren(...items);
  }

  function renderWorkload(workload: ProjectStatsWorkload[]): void {
    if (workload.length === 0) {
      projectStatsWorkload.replaceChildren(createElement('li', 'project-stats-empty', 'No open tasks to show.'));
      return;
    }

    const rows = workload.map((person) => {
      const item = createElement('li', 'project-stats-person');
      const heading = createElement('div', 'project-stats-person-heading');
      heading.append(
        createElement('strong', 'project-stats-person-name', person.assignee_name),
        createElement('span', 'project-stats-person-total', `${person.total} ${person.total === 1 ? 'task' : 'tasks'}`),
      );

      const bar = createElement('div', 'project-stats-stack');
      bar.setAttribute('role', 'img');
      const statusText = STATUSES
        .filter(({ key }) => person[key] > 0)
        .map(({ key, label }) => `${person[key]} ${label.toLowerCase()}`);
      const attentionText = [
        person.blocked > 0 ? `${person.blocked} blocked` : '',
        person.overdue > 0 ? `${person.overdue} overdue` : '',
      ].filter(Boolean);
      bar.setAttribute('aria-label', [
        `${person.assignee_name}: ${person.total} open ${person.total === 1 ? 'task' : 'tasks'}`,
        ...statusText,
        ...attentionText,
      ].join(', '));
      for (const { key } of STATUSES) {
        if (person[key] < 1) continue;
        const segment = createElement('span', `project-stats-segment is-${key}`);
        segment.style.width = `${(person[key] / person.total) * 100}%`;
        bar.append(segment);
      }

      const counts = createElement('ul', 'project-stats-counts');
      for (const { key, label } of STATUSES) {
        const count = createElement('li', `project-stats-count is-${key}`);
        count.append(
          createElement('span', 'project-stats-count-label', label),
          createElement('strong', 'project-stats-count-value', String(person[key])),
        );
        counts.append(count);
      }
      const attention = createElement('p', 'project-stats-attention');
      const attentionLabels = [
        person.blocked > 0 ? `${person.blocked} blocked` : '',
        person.overdue > 0 ? `${person.overdue} overdue` : '',
      ].filter(Boolean);
      attention.textContent = attentionLabels.length > 0 ? attentionLabels.join(' · ') : 'No blocked or overdue tasks';
      item.append(heading, bar, counts, attention);
      return item;
    });
    projectStatsWorkload.replaceChildren(...rows);
  }

  function renderCompleted(weeks: ProjectStatsWeek[]): void {
    const maximum = Math.max(1, ...weeks.map((week) => week.completed_count));
    const items = weeks.map((week) => {
      const date = new Date(`${week.week_start}T00:00:00Z`);
      const label = Number.isNaN(date.getTime())
        ? week.week_start
        : new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' }).format(date);
      const item = createElement('li', 'project-stats-week');
      item.setAttribute('aria-label', `Week of ${label}: ${week.completed_count} tasks completed`);
      const count = createElement('span', 'project-stats-week-count', String(week.completed_count));
      const track = createElement('div', 'project-stats-week-track');
      const bar = createElement('span', 'project-stats-week-bar');
      bar.style.height = `${week.completed_count === 0 ? 0 : Math.max(5, (week.completed_count / maximum) * 100)}%`;
      track.append(bar);
      item.append(count, track, createElement('span', 'project-stats-week-label', label));
      return item;
    });
    projectStatsCompleted.replaceChildren(...items);
  }

  function reset(): void {
    requestVersion++;
    loadedProjectId = null;
    etag = null;
    projectStatsStatus.textContent = '';
    projectStatsSummary.replaceChildren();
    projectStatsWorkload.replaceChildren();
    projectStatsCompleted.replaceChildren();
    options.view.setAttribute('aria-busy', 'false');
  }

  async function load(projectId: number): Promise<void> {
    const currentRequest = ++requestVersion;
    const hasCurrentStats = loadedProjectId === projectId;
    projectStatsStatus.textContent = hasCurrentStats
      ? 'Updating project statistics…'
      : 'Loading project statistics…';
    if (!hasCurrentStats) {
      projectStatsSummary.replaceChildren();
      projectStatsWorkload.replaceChildren();
      projectStatsCompleted.replaceChildren();
      etag = null;
    }
    options.view.setAttribute('aria-busy', 'true');
    try {
      const result = await options.loadStats(projectId, hasCurrentStats ? etag : null);
      if (currentRequest !== requestVersion || options.getProject()?.id !== projectId) return;
      if (result.stats !== null) {
        renderSummary(result.stats.summary);
        renderWorkload(result.stats.workload);
        renderCompleted(result.stats.completed_by_week);
        loadedProjectId = projectId;
      }
      etag = result.etag;
      projectStatsStatus.textContent = '';
      options.view.setAttribute('aria-busy', 'false');
    } catch (error) {
      if (currentRequest !== requestVersion || options.getProject()?.id !== projectId) return;
      options.view.setAttribute('aria-busy', 'false');
      if (error instanceof Error && 'status' in error && error.status === 401) {
        options.onUnauthorized();
      }
      projectStatsStatus.textContent = hasCurrentStats
        ? 'Could not refresh project statistics. Try again.'
        : 'Could not load project statistics. Try again.';
    }
  }

  return { view: options.view, load, reset };
}
