import { api } from './api.js';
import type { Project } from './types.js';

type ProjectIdentity = Pick<Project, 'id' | 'name'>;
type DeletedProject = ProjectIdentity & { purge_after: string };

export function initProjectDeletionUi(options: {
  getProject: () => ProjectIdentity | null;
  getRole: () => string | undefined;
  getWorkspaceId: () => number | undefined;
  onDeleted: (project: ProjectIdentity) => void | Promise<void>;
  onRestored: (project: ProjectIdentity) => void | Promise<void>;
  report: (message: string, isError?: boolean) => void;
  request?: typeof api;
  doc?: Document;
}) {
  const doc = options.doc ?? document;
  const request = options.request ?? api;
  const openButton = doc.querySelector<HTMLButtonElement>('#delete-project-button')!;
  const dialog = doc.querySelector<HTMLDialogElement>('#delete-project-dialog')!;
  const form = doc.querySelector<HTMLFormElement>('#delete-project-form')!;
  const projectName = doc.querySelector<HTMLElement>('#delete-project-target')!;
  const input = doc.querySelector<HTMLInputElement>('#delete-project-name')!;
  const confirm = doc.querySelector<HTMLButtonElement>('#delete-project-confirm')!;
  const cancel = doc.querySelector<HTMLButtonElement>('#delete-project-cancel')!;
  const errorMessage = doc.querySelector<HTMLElement>('#delete-project-error')!;
  const panel = doc.querySelector<HTMLElement>('#deleted-projects-panel')!;
  const list = doc.querySelector<HTMLUListElement>('#deleted-projects-list')!;
  const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
  let target: { project: ProjectIdentity; workspaceId: number } | null = null;
  let pending = false;
  let loadVersion = 0;

  function close(): void {
    if (pending || !dialog.open) return;
    dialog.close();
    target = null;
    openButton.focus();
  }

  function clear(): void {
    loadVersion++;
    panel.hidden = true;
    list.replaceChildren();
    close();
  }

  async function load(): Promise<void> {
    const workspaceId = options.getWorkspaceId();
    if (options.getRole() !== 'admin' || workspaceId === undefined) return;
    const version = ++loadVersion;
    try {
      const { projects } = await request<{ projects: DeletedProject[] }>('/projects/deleted');
      if (version !== loadVersion || options.getWorkspaceId() !== workspaceId) return;
      panel.hidden = projects.length === 0;
      list.replaceChildren(...projects.map((project) => renderProject(project, workspaceId)));
    } catch (error) {
      if (version === loadVersion) options.report(error instanceof Error ? error.message : 'Could not load deleted projects.', true);
    }
  }

  function renderProject(project: DeletedProject, workspaceId: number): HTMLLIElement {
    const row = doc.createElement('li');
    const name = doc.createElement('span');
    name.textContent = project.name;
    const deadline = doc.createElement('span');
    deadline.textContent = `Restore by ${dateFormat.format(new Date(project.purge_after))}`;
    const restore = doc.createElement('button');
    restore.type = 'button';
    restore.className = 'button button-quiet';
    restore.textContent = 'Restore';
    restore.setAttribute('aria-label', `Restore ${project.name}`);
    restore.addEventListener('click', async () => {
      if (restore.disabled || options.getWorkspaceId() !== workspaceId) return;
      restore.disabled = true;
      try {
        const result = await request<{ project: ProjectIdentity }>(`/projects/${project.id}/restore`, { method: 'POST' });
        if (options.getWorkspaceId() !== workspaceId) return;
        await options.onRestored(result.project);
        await load();
      } catch (error) {
        if (options.getWorkspaceId() === workspaceId) options.report(error instanceof Error ? error.message : 'Could not restore the project.', true);
      } finally {
        restore.disabled = false;
      }
    });
    row.append(name, deadline, restore);
    return row;
  }

  openButton.addEventListener('click', () => {
    const project = options.getProject();
    const workspaceId = options.getWorkspaceId();
    if (options.getRole() !== 'admin' || project === null || workspaceId === undefined) return;
    target = { project, workspaceId };
    projectName.textContent = project.name;
    input.value = '';
    confirm.disabled = true;
    errorMessage.hidden = true;
    dialog.showModal();
    input.focus();
  });
  cancel.addEventListener('click', close);
  dialog.addEventListener('cancel', (event) => {
    event.preventDefault();
    close();
  });
  input.addEventListener('input', () => {
    confirm.disabled = pending || input.value !== target?.project.name;
  });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const current = target;
    if (pending || current === null || input.value !== current.project.name
      || options.getWorkspaceId() !== current.workspaceId || options.getProject()?.id !== current.project.id) return;
    pending = true;
    input.disabled = confirm.disabled = cancel.disabled = true;
    errorMessage.hidden = true;
    let result: { project: ProjectIdentity };
    try {
      result = await request<{ project: ProjectIdentity }>(`/projects/${current.project.id}`, {
        method: 'DELETE', body: JSON.stringify({ name: input.value }),
      });
    } catch (error) {
      errorMessage.textContent = error instanceof Error ? error.message : 'Could not delete the project.';
      errorMessage.hidden = false;
      return;
    } finally {
      pending = false;
      input.disabled = confirm.disabled = cancel.disabled = false;
      if (options.getWorkspaceId() !== current.workspaceId) close();
    }
    close();
    if (options.getWorkspaceId() !== current.workspaceId) return;
    try {
      await options.onDeleted(result.project);
    } catch (error) {
      options.report(error instanceof Error ? error.message : 'Could not refresh projects.', true);
    }
  });

  return { clear, load, close, isOpen: () => dialog.open };
}
