import { api } from './api-c96a28d6bb6c.js';
export function initProjectMoveUi(options) {
    const doc = options.doc ?? document;
    const request = options.request ?? api;
    const openButton = doc.querySelector('#move-project-button');
    const dialog = doc.querySelector('#move-project-dialog');
    const form = doc.querySelector('#move-project-form');
    const select = doc.querySelector('#move-project-destination');
    const confirm = doc.querySelector('#move-project-confirm');
    const cancel = doc.querySelector('#move-project-cancel');
    const status = doc.querySelector('#move-project-status');
    const name = doc.querySelector('#move-project-name');
    let project = null;
    let destinations = new Set();
    let pending = false;
    function close() {
        if (pending || !dialog.open)
            return;
        project = null;
        dialog.close();
        openButton.focus();
    }
    openButton.addEventListener('click', async () => {
        const active = options.getProject();
        if (active === null || options.getRole() !== 'admin' || options.getWorkspaceId() !== active.workspace_id)
            return;
        project = active;
        destinations = new Set();
        name.textContent = active.name;
        select.replaceChildren();
        select.value = '';
        select.disabled = confirm.disabled = true;
        status.textContent = 'Loading workspaces…';
        dialog.showModal();
        try {
            const { workspaces } = await request(`/projects/${active.id}/move-destinations`);
            if (project !== active)
                return;
            const placeholder = doc.createElement('option');
            placeholder.value = '';
            placeholder.textContent = 'Choose a destination';
            select.replaceChildren(placeholder, ...workspaces.map((workspace) => {
                destinations.add(workspace.id);
                const option = doc.createElement('option');
                option.value = String(workspace.id);
                option.textContent = workspace.name;
                return option;
            }));
            status.textContent = workspaces.length === 0 ? 'You need to be an admin of another active workspace to move this project.' : '';
            select.disabled = workspaces.length === 0;
            if (workspaces.length > 0)
                select.focus();
        }
        catch (error) {
            if (project === active)
                status.textContent = error instanceof Error ? error.message : 'Could not load destinations.';
        }
    });
    cancel.addEventListener('click', close);
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        close();
    });
    select.addEventListener('change', () => { confirm.disabled = pending || !destinations.has(Number(select.value)); });
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const active = project;
        const destination = Number(select.value);
        if (pending || active === null || !destinations.has(destination)
            || options.getWorkspaceId() !== active.workspace_id || options.getProject()?.id !== active.id)
            return;
        pending = true;
        select.disabled = confirm.disabled = cancel.disabled = true;
        status.textContent = 'Moving project…';
        let result;
        try {
            result = await request(`/projects/${active.id}/move`, {
                method: 'POST', body: JSON.stringify({ workspace_id: destination }),
            });
        }
        catch (error) {
            status.textContent = error instanceof Error ? error.message : 'Could not move the project.';
            return;
        }
        finally {
            pending = false;
            select.disabled = confirm.disabled = cancel.disabled = false;
            if (options.getWorkspaceId() !== active.workspace_id)
                close();
        }
        close();
        if (options.getWorkspaceId() !== active.workspace_id)
            return;
        try {
            await options.onMoved(result.project);
        }
        catch (error) {
            options.report(error instanceof Error ? error.message : 'Project moved. Could not open it.', true);
        }
    });
    return { close, isOpen: () => dialog.open };
}
