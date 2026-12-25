import { api } from './api-e91bd669ba49.js';
function projectCount(count) {
    return `${count} ${count === 1 ? 'project' : 'projects'}`;
}
export function pendingBulkMoveText(count) {
    return count === 0 ? '' : ` ${projectCount(count)} pending deletion will stay in this workspace and block workspace deletion until purged or restored and moved.`;
}
export function initProjectMoveUi(options) {
    const doc = options.doc ?? document;
    const request = options.request ?? api;
    const openButton = doc.querySelector('#move-project-button');
    const bulkButton = options.bulk ? doc.querySelector('#move-all-projects-button') : null;
    const dialog = doc.querySelector('#move-project-dialog');
    const form = doc.querySelector('#move-project-form');
    const select = doc.querySelector('#move-project-destination');
    const confirm = doc.querySelector('#move-project-confirm');
    const cancel = doc.querySelector('#move-project-cancel');
    const status = doc.querySelector('#move-project-status');
    const name = doc.querySelector('#move-project-name');
    const heading = doc.querySelector('#move-project-heading');
    let target = null;
    let destinations = new Set();
    let pending = false;
    function close() {
        if (pending || !dialog.open)
            return;
        const opener = target?.projectId === null ? bulkButton : openButton;
        target = null;
        dialog.close();
        opener?.focus();
    }
    async function open(active) {
        if (options.getRole() !== 'admin' || options.getWorkspaceId() !== active.workspaceId)
            return;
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
            const { workspaces, project_count, pending_deletion_count } = await request(bulk ? '/projects/bulk-move' : `/projects/${active.projectId}/move-destinations`);
            if (target !== active)
                return;
            const placeholder = doc.createElement('option');
            placeholder.value = '';
            placeholder.textContent = 'Choose a destination';
            select.replaceChildren(placeholder, ...workspaces.map((workspace) => {
                if (project_count !== 0)
                    destinations.add(workspace.id);
                const option = doc.createElement('option');
                option.value = String(workspace.id);
                option.textContent = workspace.name;
                return option;
            }));
            const preview = project_count === undefined ? '' : `${projectCount(project_count)} available to move.`;
            const needsAdmin = workspaces.length === 0 ? ' You need to be an admin of another active workspace.' : '';
            status.textContent = `${preview}${pendingBulkMoveText(pending_deletion_count ?? 0)}${needsAdmin}`.trim();
            select.disabled = destinations.size === 0;
            if (!select.disabled)
                select.focus();
        }
        catch (error) {
            if (target === active)
                status.textContent = error instanceof Error ? error.message : 'Could not load destinations.';
        }
    }
    openButton.addEventListener('click', () => {
        const project = options.getProject();
        if (project !== null)
            void open({ workspaceId: project.workspace_id, projectId: project.id, name: project.name });
    });
    bulkButton?.addEventListener('click', () => {
        const workspace = options.bulk?.getWorkspace();
        if (workspace !== undefined)
            void open({ workspaceId: workspace.id, projectId: null, name: workspace.name });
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
            || (active.projectId !== null && options.getProject()?.id !== active.projectId))
            return;
        const bulk = active.projectId === null;
        pending = true;
        select.disabled = confirm.disabled = cancel.disabled = true;
        status.textContent = bulk ? 'Moving projects…' : 'Moving project…';
        let result;
        try {
            result = await request(bulk ? '/projects/bulk-move' : `/projects/${active.projectId}/move`, {
                method: 'POST', body: JSON.stringify({ workspace_id: destination }),
            });
        }
        catch (error) {
            status.textContent = error instanceof Error ? error.message : 'Could not move the projects.';
            return;
        }
        finally {
            pending = false;
            select.disabled = confirm.disabled = cancel.disabled = false;
            if (options.getWorkspaceId() !== active.workspaceId)
                close();
        }
        close();
        if (options.getWorkspaceId() !== active.workspaceId)
            return;
        try {
            if ('project' in result)
                await options.onMoved(result.project);
            else
                await options.bulk?.onMoved(result);
        }
        catch (error) {
            options.report(error instanceof Error ? error.message : 'Move completed. Could not refresh the workspace.', true);
        }
    });
    return { close, isOpen: () => dialog.open };
}
