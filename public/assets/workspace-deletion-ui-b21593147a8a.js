import { api } from './api-c96a28d6bb6c.js';
export function initWorkspaceDeletionUi(options) {
    const doc = options.doc ?? document;
    const request = options.request ?? api;
    const openButton = doc.querySelector('#delete-workspace-button');
    const dialog = doc.querySelector('#delete-workspace-dialog');
    const form = doc.querySelector('#delete-workspace-form');
    const description = doc.querySelector('#delete-workspace-description');
    const input = doc.querySelector('#delete-workspace-name');
    const projectStatus = doc.querySelector('#delete-workspace-project-status');
    const moveFields = doc.querySelector('#delete-workspace-move-fields');
    const destination = doc.querySelector('#delete-workspace-destination');
    const confirm = doc.querySelector('#delete-workspace-confirm');
    const cancel = doc.querySelector('#delete-workspace-cancel');
    const errorMessage = doc.querySelector('#delete-workspace-error');
    const deletedPanel = doc.querySelector('#deleted-workspaces-panel');
    const adminList = doc.querySelector('#deleted-workspaces-list');
    const recoveryList = doc.querySelector('#workspace-recovery-list');
    const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
    let target;
    let preview;
    let previewLoad = 0;
    let deleting = false;
    let recoveryLoad = 0;
    function updateConfirmation() {
        confirm.disabled = deleting || target === undefined || input.value !== target.name || preview === undefined
            || preview.pending_deletion_count > 0 || preview.workspaces.length === 0
            || (preview.project_count > 0 && selectedDestination() === undefined);
    }
    function selectedDestination() {
        const id = Number(destination.value);
        return preview?.workspaces.some((workspace) => workspace.id === id) ? id : undefined;
    }
    function close() {
        if (deleting || !dialog.open)
            return;
        previewLoad++;
        dialog.close();
        target = undefined;
        preview = undefined;
        openButton.focus();
    }
    async function load() {
        const loadId = ++recoveryLoad;
        try {
            const { workspaces } = await request('/workspaces/deleted');
            if (loadId !== recoveryLoad)
                return;
            deletedPanel.hidden = workspaces.length === 0;
            for (const list of [adminList, recoveryList]) {
                list.replaceChildren(...workspaces.map(renderWorkspace));
            }
        }
        catch (error) {
            if (loadId === recoveryLoad)
                options.report(error instanceof Error ? error.message : 'Could not load deleted workspaces.', true);
        }
    }
    function clear() {
        recoveryLoad++;
        deletedPanel.hidden = true;
        adminList.replaceChildren();
        recoveryList.replaceChildren();
        close();
    }
    function renderWorkspace(workspace) {
        const row = doc.createElement('li');
        const name = doc.createElement('strong');
        name.textContent = workspace.name;
        const deadline = doc.createElement('span');
        deadline.textContent = `Restore by ${dateFormat.format(new Date(workspace.purge_after))}`;
        const restore = doc.createElement('button');
        restore.type = 'button';
        restore.className = 'button button-quiet';
        restore.textContent = 'Restore';
        restore.setAttribute('aria-label', `Restore ${workspace.name}`);
        restore.addEventListener('click', async () => {
            if (restore.disabled)
                return;
            restore.disabled = true;
            try {
                const result = await request(`/workspaces/${workspace.id}/restore`, { method: 'POST' });
                await options.onRestored(result.workspace);
                await load();
            }
            catch (error) {
                options.report(error instanceof Error ? error.message : 'Could not restore the workspace.', true);
            }
            finally {
                restore.disabled = false;
            }
        });
        row.append(name, deadline, restore);
        return row;
    }
    openButton.addEventListener('click', async () => {
        target = options.getWorkspace();
        if (target?.role !== 'admin')
            return;
        const workspaceId = target.id;
        const loadId = ++previewLoad;
        preview = undefined;
        description.textContent = `Type “${target.name}” to confirm. Members and agents lose access immediately. Admins have seven days to restore the workspace before permanent deletion.`;
        input.value = '';
        confirm.textContent = 'Delete workspace';
        moveFields.hidden = true;
        destination.required = false;
        projectStatus.textContent = 'Checking projects and eligible destinations…';
        errorMessage.hidden = true;
        updateConfirmation();
        dialog.showModal();
        input.focus();
        try {
            const result = await request('/projects/bulk-move');
            if (loadId !== previewLoad || options.getWorkspace()?.id !== workspaceId)
                return;
            preview = result;
            renderPreview(result);
            updateConfirmation();
        }
        catch (error) {
            if (loadId !== previewLoad)
                return;
            projectStatus.textContent = 'Close and reopen the dialog to try again.';
            errorMessage.textContent = error instanceof Error ? error.message : 'Could not check projects.';
            errorMessage.hidden = false;
        }
    });
    function renderPreview(result) {
        if (result.pending_deletion_count > 0) {
            projectStatus.textContent = 'Projects pending deletion still block workspace deletion. Restore them or wait for permanent cleanup.';
            return;
        }
        if (result.workspaces.length === 0) {
            projectStatus.textContent = 'You must be an admin of another active workspace to delete this one.';
            return;
        }
        if (result.project_count === 0) {
            projectStatus.textContent = '';
            return;
        }
        const placeholder = doc.createElement('option');
        placeholder.value = '';
        placeholder.textContent = 'Choose a destination';
        destination.replaceChildren(placeholder, ...result.workspaces.map((workspace) => {
            const option = doc.createElement('option');
            option.value = String(workspace.id);
            option.textContent = workspace.name;
            return option;
        }));
        destination.value = '';
        destination.required = true;
        moveFields.hidden = false;
        const label = result.project_count === 1 ? 'project' : 'projects';
        projectStatus.textContent = `Move ${result.project_count} ${label} to another workspace to continue.`;
        confirm.textContent = 'Move projects and delete workspace';
    }
    cancel.addEventListener('click', close);
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        close();
    });
    input.addEventListener('input', updateConfirmation);
    destination.addEventListener('change', updateConfirmation);
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        updateConfirmation();
        if (confirm.disabled || target === undefined || options.getWorkspace()?.id !== target.id)
            return;
        const workspaceId = target.id;
        const destinationId = preview?.project_count ? selectedDestination() : undefined;
        deleting = true;
        input.disabled = true;
        destination.disabled = true;
        cancel.disabled = true;
        errorMessage.hidden = true;
        updateConfirmation();
        let result;
        try {
            result = await request(`/workspaces/${workspaceId}`, {
                method: 'DELETE',
                body: JSON.stringify({ name: input.value, destination_workspace_id: destinationId }),
            });
        }
        catch (error) {
            errorMessage.textContent = error instanceof Error ? error.message : 'Could not delete the workspace.';
            errorMessage.hidden = false;
            return;
        }
        finally {
            deleting = false;
            input.disabled = false;
            destination.disabled = false;
            cancel.disabled = false;
            if (options.getWorkspace()?.id !== workspaceId)
                close();
            updateConfirmation();
        }
        close();
        if (options.getWorkspace()?.id !== workspaceId)
            return;
        try {
            await options.onDeleted(result.workspace, destinationId);
        }
        catch (error) {
            options.report(error instanceof Error ? error.message : 'Could not refresh the workspace.', true);
        }
    });
    return { load, clear, close, isOpen: () => dialog.open };
}
