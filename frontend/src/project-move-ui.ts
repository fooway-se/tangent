import { api } from './api.js';
import type { Project, Workspace } from './types.js';

type MoveProject = Pick<Project, 'id' | 'name' | 'workspace_id'>;
type MoveTarget = { workspaceId: number; projectId: number | null; name: string };
export type BulkMoveResult = { moved_count: number; pending_deletion_count: number };
export type BulkMovePreview = { workspaces: Workspace[]; project_count: number; pending_deletion_count: number };
type MovePreview = Pick<BulkMovePreview, 'workspaces'> & Partial<BulkMovePreview>;

function projectCount(count: number): string {
  return `${count} ${count === 1 ? 'project' : 'projects'}`;
}

export function pendingBulkMoveText(count: number): string {
  return count === 0 ? '' : ` ${projectCount(count)} pending deletion will stay in this workspace and block workspace deletion until purged or restored and moved.`;
}

export function initProjectMoveUi(options: {
  getProject: () => MoveProject | null;
  getRole: () => string | undefined;
  getWorkspaceId: () => number | undefined;
  onMoved: (project: MoveProject) => void | Promise<void>;
  bulk?: {
    getWorkspace: () => Pick<Workspace, 'id' | 'name'> | undefined;
    onMoved: (result: BulkMoveResult) => void | Promise<void>;
  };
  report: (message: string, isError?: boolean) => void;
  request?: typeof api;
  doc?: Document;
}) {
  const doc = options.doc ?? document;
  const request = options.request ?? api;
  const openButton = doc.querySelector<HTMLButtonElement>('#move-project-button')!;
  const bulkButton = options.bulk ? doc.querySelector<HTMLButtonElement>('#move-all-projects-button') : null;
  const dialog = doc.querySelector<HTMLDialogElement>('#move-project-dialog')!;
  const form = doc.querySelector<HTMLFormElement>('#move-project-form')!;
  const select = doc.querySelector<HTMLSelectElement>('#move-project-destination')!;
  const confirm = doc.querySelector<HTMLButtonElement>('#move-project-confirm')!;
  const cancel = doc.querySelector<HTMLButtonElement>('#move-project-cancel')!;
  const status = doc.querySelector<HTMLElement>('#move-project-status')!;
  const name = doc.querySelector<HTMLElement>('#move-project-name')!;
  const heading = doc.querySelector<HTMLElement>('#move-project-heading')!;
  let target: MoveTarget | null = null;
  let destinations = new Set<number>();
  let pending = false;

  function close(): void {
    if (pending || !dialog.open) return;
    const opener = target?.projectId === null ? bulkButton : openButton;
    target = null;
    dialog.close();
    opener?.focus();
  }

  async function open(active: MoveTarget): Promise<void> {
    if (options.getRole() !== 'admin' || options.getWorkspaceId() !== active.workspaceId) return;
    target = active;
    destinations = new Set();
    const bulk = active.projectId === null;
    name.textContent = bulk ? `projects in ${active.name}` : active.name;
    heading.textContent = confirm.textContent = bulk ? 'Move all projects' : 'Move project';
    select.replaceChildren();
    select.value = '';
    select.disabled = confirm.disabled = true;
    status.textContent = 'Loading workspaces…';
    dialog.showModal();
    try {
      const { workspaces, project_count, pending_deletion_count } = await request<MovePreview>(
        bulk ? '/projects/bulk-move' : `/projects/${active.projectId}/move-destinations`,
      );
      if (target !== active) return;
      const placeholder = doc.createElement('option');
      placeholder.value = '';
      placeholder.textContent = 'Choose a destination';
      select.replaceChildren(placeholder, ...workspaces.map((workspace) => {
        if (project_count !== 0) destinations.add(workspace.id);
        const option = doc.createElement('option');
        option.value = String(workspace.id);
        option.textContent = workspace.name;
        return option;
      }));
      const preview = project_count === undefined ? '' : `${projectCount(project_count)} available to move.`;
      const needsAdmin = workspaces.length === 0 ? ' You need to be an admin of another active workspace.' : '';
      status.textContent = `${preview}${pendingBulkMoveText(pending_deletion_count ?? 0)}${needsAdmin}`.trim();
      select.disabled = destinations.size === 0;
      if (!select.disabled) select.focus();
    } catch (error) {
      if (target === active) status.textContent = error instanceof Error ? error.message : 'Could not load destinations.';
    }
  }

  openButton.addEventListener('click', () => {
    const project = options.getProject();
    if (project !== null) void open({ workspaceId: project.workspace_id, projectId: project.id, name: project.name });
  });
  bulkButton?.addEventListener('click', () => {
    const workspace = options.bulk?.getWorkspace();
    if (workspace !== undefined) void open({ workspaceId: workspace.id, projectId: null, name: workspace.name });
  });
  cancel.addEventListener('click', close);
  dialog.addEventListener('cancel', (event) => {
    event.preventDefault();
    close();
  });
  select.addEventListener('change', () => { confirm.disabled = pending || !destinations.has(Number(select.value)); });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const active = target;
    const destination = Number(select.value);
    if (pending || active === null || !destinations.has(destination)
      || options.getWorkspaceId() !== active.workspaceId
      || (active.projectId !== null && options.getProject()?.id !== active.projectId)) return;
    const bulk = active.projectId === null;
    pending = true;
    select.disabled = confirm.disabled = cancel.disabled = true;
    status.textContent = bulk ? 'Moving projects…' : 'Moving project…';
    let result: { project: MoveProject } | BulkMoveResult;
    try {
      result = await request<{ project: MoveProject } | BulkMoveResult>(bulk ? '/projects/bulk-move' : `/projects/${active.projectId}/move`, {
        method: 'POST', body: JSON.stringify({ workspace_id: destination }),
      });
    } catch (error) {
      status.textContent = error instanceof Error ? error.message : 'Could not move the projects.';
      return;
    } finally {
      pending = false;
      select.disabled = confirm.disabled = cancel.disabled = false;
      if (options.getWorkspaceId() !== active.workspaceId) close();
    }
    close();
    if (options.getWorkspaceId() !== active.workspaceId) return;
    try {
      if ('project' in result) await options.onMoved(result.project);
      else await options.bulk?.onMoved(result);
    } catch (error) {
      options.report(error instanceof Error ? error.message : 'Move completed. Could not refresh the workspace.', true);
    }
  });

  return { close, isOpen: () => dialog.open };
}
