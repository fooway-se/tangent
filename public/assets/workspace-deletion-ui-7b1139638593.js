import { api } from './api-c96a28d6bb6c.js';
export function initWorkspaceDeletionUi(options) {
    const doc = options.doc ?? document;
    const request = options.request ?? api;
    const openButton = doc.querySelector('#delete-workspace-button');
    const dialog = doc.querySelector('#delete-workspace-dialog');
    const form = doc.querySelector('#delete-workspace-form');
    const description = doc.querySelector('#delete-workspace-description');
    const input = doc.querySelector('#delete-workspace-name');
    const confirm = doc.querySelector('#delete-workspace-confirm');
    const cancel = doc.querySelector('#delete-workspace-cancel');
    const errorMessage = doc.querySelector('#delete-workspace-error');
    const deletedPanel = doc.querySelector('#deleted-workspaces-panel');
    const adminList = doc.querySelector('#deleted-workspaces-list');
    const recoveryList = doc.querySelector('#workspace-recovery-list');
    const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
    let target;
    let deleting = false;
    let recoveryLoad = 0;
    function updateConfirmation() {
        confirm.disabled = deleting || target === undefined || input.value !== target.name;
    }
    function close() {
        if (deleting)
            return;
        dialog.close();
        target = undefined;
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
    openButton.addEventListener('click', () => {
        target = options.getWorkspace();
        if (target?.role !== 'admin')
            return;
        description.textContent = `Type “${target.name}” to confirm. Members and agents lose access immediately. Admins have seven days to restore the workspace before permanent deletion. Workspaces with projects cannot be deleted.`;
        input.value = '';
        errorMessage.hidden = true;
        updateConfirmation();
        dialog.showModal();
        input.focus();
    });
    cancel.addEventListener('click', close);
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        close();
    });
    input.addEventListener('input', updateConfirmation);
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (deleting || target === undefined || input.value !== target.name || options.getWorkspace()?.id !== target.id)
            return;
        deleting = true;
        input.disabled = true;
        cancel.disabled = true;
        errorMessage.hidden = true;
        updateConfirmation();
        let result;
        try {
            result = await request(`/workspaces/${target.id}`, {
                method: 'DELETE',
                body: JSON.stringify({ name: input.value }),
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
            cancel.disabled = false;
            updateConfirmation();
        }
        close();
        try {
            await options.onDeleted(result.workspace);
        }
        catch (error) {
            options.report(error instanceof Error ? error.message : 'Could not refresh the workspace.', true);
        }
    });
    return { load, clear, close, isOpen: () => dialog.open };
}
