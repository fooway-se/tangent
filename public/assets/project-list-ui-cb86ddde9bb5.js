import { PROJECT_PRIORITY_LABELS, PROJECT_PRIORITY_ORDER, PROJECT_STATUS_LABELS, PROJECT_STATUS_ORDER, } from './types-761e86772866.js';
import { parseGitHubRepositorySelection } from './github-repository-selection-0e4af8a24b46.js';
export function initProjectListUi(options) {
    const doc = options.doc ?? document;
    const projectList = required('#project-list');
    const projectSidebarList = required('#project-sidebar-list');
    const emptyProjects = required('#empty-projects');
    const projectSidebarEmpty = required('#project-sidebar-empty');
    const projectForm = required('#project-form');
    const projectFormPanel = required('#project-form-panel');
    const toggleProjectFormButton = required('#toggle-project-form');
    const cancelProjectFormButton = required('#cancel-project-form');
    const githubRepositorySelect = required('#project-github-repository');
    const listeners = new AbortController();
    function required(selector) {
        const element = doc.querySelector(selector);
        if (element === null)
            throw new Error(`Missing project list element: ${selector}`);
        return element;
    }
    function projectStatusLabel(status) {
        return PROJECT_STATUS_LABELS[status];
    }
    function projectPriorityLabel(priority) {
        return PROJECT_PRIORITY_LABELS[priority];
    }
    function updateEmptyStates(projects) {
        const isEmpty = projects.length === 0;
        const hasPinnedProjects = projects.some((project) => project.is_pinned === true);
        const isAdmin = options.getRole() === 'admin';
        emptyProjects.hidden = !isEmpty;
        projectSidebarEmpty.hidden = hasPinnedProjects;
        if (isEmpty) {
            emptyProjects.textContent = isAdmin
                ? 'No projects yet.'
                : "You're not a member of any projects yet. Ask a workspace admin to add you.";
            projectSidebarEmpty.textContent = isAdmin ? 'No projects yet.' : 'No project access yet.';
        }
        else if (!hasPinnedProjects) {
            projectSidebarEmpty.textContent = 'Pin projects to add quick links here.';
        }
    }
    function closeForm() {
        projectForm.reset();
        projectFormPanel.hidden = true;
        toggleProjectFormButton.focus();
    }
    function toggleForm() {
        if (!projectFormPanel.hidden) {
            closeForm();
            return;
        }
        projectFormPanel.hidden = false;
        projectForm.querySelector('input[name="name"]')?.focus();
    }
    async function load() {
        projectList.replaceChildren();
        projectSidebarList.replaceChildren();
        emptyProjects.hidden = false;
        projectSidebarEmpty.hidden = false;
        emptyProjects.textContent = 'Loading projects…';
        projectSidebarEmpty.textContent = 'Loading projects…';
        let result;
        try {
            result = await options.api('/projects');
        }
        catch (error) {
            emptyProjects.textContent = 'Could not load projects.';
            projectSidebarEmpty.textContent = 'Could not load projects.';
            throw error;
        }
        const projects = [...result.projects].sort((left, right) => (PROJECT_STATUS_ORDER[left.status] - PROJECT_STATUS_ORDER[right.status]
            || PROJECT_PRIORITY_ORDER[left.priority] - PROJECT_PRIORITY_ORDER[right.priority]
            || left.name.localeCompare(right.name)));
        updateEmptyStates(projects);
        for (const project of projects) {
            const item = doc.createElement('li');
            item.className = 'project-card';
            item.dataset.projectId = String(project.id);
            const details = doc.createElement('div');
            details.className = 'project-card-details';
            const name = doc.createElement('p');
            name.className = 'project-name';
            name.textContent = project.name;
            const description = doc.createElement('p');
            description.className = 'project-description';
            description.textContent = project.description || project.slug;
            details.append(name, description);
            const actions = doc.createElement('div');
            actions.className = 'project-card-actions';
            const state = doc.createElement('span');
            state.className = 'project-status';
            state.textContent = projectStatusLabel(project.status);
            state.classList.toggle('is-paused', project.status === 'paused');
            state.classList.toggle('is-read-only', project.status === 'completed' || project.status === 'archived');
            const priority = project.priority ?? 'normal';
            let priorityControl;
            if (options.getRole() === 'admin') {
                const select = doc.createElement('select');
                select.className = 'project-priority-select';
                select.setAttribute('aria-label', `${project.name} priority`);
                for (const value of ['high', 'normal', 'low']) {
                    const option = doc.createElement('option');
                    option.value = value;
                    option.textContent = projectPriorityLabel(value);
                    select.append(option);
                }
                select.value = priority;
                select.addEventListener('change', () => {
                    const previousPriority = priority;
                    void options.api(`/projects/${project.id}`, {
                        method: 'PATCH',
                        body: JSON.stringify({ priority: select.value }),
                    }).then(async () => {
                        options.report(`${project.name} priority updated.`);
                        try {
                            await load();
                        }
                        catch (error) {
                            options.report(error instanceof Error ? error.message : 'Project priority was updated, but the list could not be refreshed.', true);
                        }
                    }).catch((error) => {
                        select.value = previousPriority;
                        options.report(error instanceof Error ? error.message : 'Could not update project priority.', true);
                    });
                });
                priorityControl = select;
            }
            else {
                const label = doc.createElement('span');
                label.className = 'project-priority';
                label.textContent = `${projectPriorityLabel(priority)} priority`;
                priorityControl = label;
            }
            const pin = doc.createElement('button');
            pin.className = 'button button-quiet project-pin-button';
            pin.type = 'button';
            pin.textContent = project.is_pinned === true ? 'Unpin' : 'Pin';
            pin.setAttribute('aria-label', `${project.is_pinned === true ? 'Unpin' : 'Pin'} ${project.name}`);
            pin.addEventListener('click', () => {
                const willPin = project.is_pinned !== true;
                pin.disabled = true;
                void options.api(`/projects/${project.id}/pin`, {
                    method: willPin ? 'PUT' : 'DELETE',
                }).then(async () => {
                    options.report(willPin ? `${project.name} pinned.` : `${project.name} unpinned.`);
                    try {
                        await load();
                    }
                    catch (error) {
                        options.report(error instanceof Error ? error.message : 'Pin saved, but the project list could not be refreshed.', true);
                    }
                }).catch((error) => {
                    pin.disabled = false;
                    options.report(error instanceof Error ? error.message : 'Could not update project pin.', true);
                });
            });
            const open = doc.createElement('button');
            open.className = 'button button-quiet';
            open.type = 'button';
            open.textContent = 'Open';
            open.addEventListener('click', () => options.openProject(project.id));
            actions.append(state, priorityControl, pin, open);
            item.append(details, actions);
            projectList.append(item);
            if (project.is_pinned === true) {
                const sidebarItem = doc.createElement('li');
                const sidebarButton = doc.createElement('button');
                sidebarButton.type = 'button';
                sidebarButton.className = 'project-sidebar-link';
                sidebarButton.dataset.projectId = String(project.id);
                sidebarButton.classList.toggle('is-active', options.getActiveProjectId() === project.id);
                sidebarButton.textContent = project.name;
                sidebarButton.setAttribute('aria-label', `${project.name}, ${projectStatusLabel(project.status)}`);
                sidebarButton.addEventListener('click', () => options.openProject(project.id));
                sidebarItem.append(sidebarButton);
                projectSidebarList.append(sidebarItem);
            }
        }
        window.requestAnimationFrame(options.onRendered);
    }
    async function createProject(event) {
        event.preventDefault();
        const values = new FormData(projectForm);
        try {
            const githubRepositorySelection = parseGitHubRepositorySelection(githubRepositorySelect.value);
            await options.api('/projects', {
                method: 'POST',
                body: JSON.stringify({
                    name: values.get('name'),
                    description: values.get('description'),
                    github_installation_id: githubRepositorySelection?.installation_id ?? null,
                    github_repository_id: githubRepositorySelection?.repository_id ?? null,
                    github_repository_owner: githubRepositorySelection?.owner ?? null,
                    github_repository_name: githubRepositorySelection?.name ?? null,
                }),
            });
            closeForm();
            options.report('Project created.');
            await load();
        }
        catch (error) {
            if (!projectFormPanel.hidden)
                projectForm.querySelector('input[name="name"]')?.focus();
            options.report(error instanceof Error ? error.message : 'Could not create project.', true);
        }
    }
    toggleProjectFormButton.addEventListener('click', toggleForm, { signal: listeners.signal });
    cancelProjectFormButton.addEventListener('click', closeForm, { signal: listeners.signal });
    projectForm.addEventListener('submit', (event) => void createProject(event), { signal: listeners.signal });
    return {
        load,
        isFormOpen: () => !projectFormPanel.hidden,
        toggleForm,
        closeForm,
        dispose: () => listeners.abort(),
    };
}
