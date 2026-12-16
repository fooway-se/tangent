import { api } from './api-c96a28d6bb6c.js';
export function initProjectDeletionUi(options) {
    const doc = options.doc ?? document;
    const request = options.request ?? api;
    const openButton = doc.querySelector('#delete-project-button');
    const dialog = doc.querySelector('#delete-project-dialog');
    const form = doc.querySelector('#delete-project-form');
    const projectName = doc.querySelector('#delete-project-target');
    const input = doc.querySelector('#delete-project-name');
    const confirm = doc.querySelector('#delete-project-confirm');
    const cancel = doc.querySelector('#delete-project-cancel');
    const errorMessage = doc.querySelector('#delete-project-error');
    const panel = doc.querySelector('#deleted-projects-panel');
    const list = doc.querySelector('#deleted-projects-list');
    const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
    let target = null;
    let pending = false;
    let loadVersion = 0;
    function close() {
        if (pending || !dialog.open)
            return;
        dialog.close();
        target = null;
        openButton.focus();
    }
    function clear() {
        loadVersion++;
        panel.hidden = true;
        list.replaceChildren();
        close();
    }
    async function load() {
        const workspaceId = options.getWorkspaceId();
        if (options.getRole() !== 'admin' || workspaceId === undefined)
            return;
        const version = ++loadVersion;
        try {
            const { projects } = await request('/projects/deleted');
            if (version !== loadVersion || options.getWorkspaceId() !== workspaceId)
                return;
            panel.hidden = projects.length === 0;
            list.replaceChildren(...projects.map((project) => renderProject(project, workspaceId)));
        }
        catch (error) {
            if (version === loadVersion)
                options.report(error instanceof Error ? error.message : 'Could not load deleted projects.', true);
        }
    }
    function renderProject(project, workspaceId) {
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
            if (restore.disabled || options.getWorkspaceId() !== workspaceId)
                return;
            restore.disabled = true;
            try {
                const result = await request(`/projects/${project.id}/restore`, { method: 'POST' });
                if (options.getWorkspaceId() !== workspaceId)
                    return;
                await options.onRestored(result.project);
                await load();
            }
            catch (error) {
                if (options.getWorkspaceId() === workspaceId)
                    options.report(error instanceof Error ? error.message : 'Could not restore the project.', true);
            }
            finally {
                restore.disabled = false;
            }
        });
        row.append(name, deadline, restore);
        return row;
    }
    openButton.addEventListener('click', () => {
        const project = options.getProject();
        const workspaceId = options.getWorkspaceId();
        if (options.getRole() !== 'admin' || project === null || workspaceId === undefined)
            return;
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
            || options.getWorkspaceId() !== current.workspaceId || options.getProject()?.id !== current.project.id)
            return;
        pending = true;
        input.disabled = confirm.disabled = cancel.disabled = true;
        errorMessage.hidden = true;
        let result;
        try {
            result = await request(`/projects/${current.project.id}`, {
                method: 'DELETE', body: JSON.stringify({ name: input.value }),
            });
        }
        catch (error) {
            errorMessage.textContent = error instanceof Error ? error.message : 'Could not delete the project.';
            errorMessage.hidden = false;
            return;
        }
        finally {
            pending = false;
            input.disabled = confirm.disabled = cancel.disabled = false;
            if (options.getWorkspaceId() !== current.workspaceId)
                close();
        }
        close();
        if (options.getWorkspaceId() !== current.workspaceId)
            return;
        try {
            await options.onDeleted(result.project);
        }
        catch (error) {
            options.report(error instanceof Error ? error.message : 'Could not refresh projects.', true);
        }
    });
    return { clear, load, close, isOpen: () => dialog.open };
}
