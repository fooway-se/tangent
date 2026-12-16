import { api } from './api.js';
import type {
  InviteDelivery,
  AgentCapability,
  AgentIdentity,
  Project,
  Role,
  User,
  Workspace,
  WorkspaceInvite,
  WorkspaceMember,
} from './types.js';

export type WorkspaceAdminTab = 'members' | 'invites' | 'agents' | 'workspaces' | 'notifications';

interface EmailNotificationSettings {
  enabled: boolean;
  frequency: 'daily' | 'every_other_day' | 'weekly';
  time_zone: string;
  next_send_at: string | null;
}

export interface WorkspaceAdminUiController {
  open(): void;
  load(): Promise<void>;
  switchTab(tab: WorkspaceAdminTab): void;
  currentTab(): WorkspaceAdminTab;
  focusSelectedTab(): void;
  hasOpenDialog(): boolean;
  closeOpenDialogs(): void;
  closeCurrentDialog(): boolean;
  dispose(): void;
}

export function initWorkspaceAdminUi(options: {
  getUser: () => User | null;
  getWorkspace: () => Workspace | undefined;
  onWorkspaceRenamed: (workspace: Workspace) => void;
  isVisible: () => boolean;
  report: (message: string, isError?: boolean) => void;
  request?: typeof api;
  doc?: Document;
}): WorkspaceAdminUiController {
  const doc = options.doc ?? document;
  const request = options.request ?? api;
  const tabs = required<HTMLElement>('#workspace-admin-tabs');
  const membersTab = required<HTMLButtonElement>('#workspace-admin-members-tab');
  const invitesTab = required<HTMLButtonElement>('#workspace-admin-invites-tab');
  const agentsTab = required<HTMLButtonElement>('#workspace-admin-agents-tab');
  const workspacesTab = required<HTMLButtonElement>('#workspace-admin-workspaces-tab');
  const notificationsTab = required<HTMLButtonElement>('#workspace-admin-notifications-tab');
  const membersPanel = required<HTMLElement>('#workspace-admin-members-panel');
  const invitesPanel = required<HTMLElement>('#workspace-admin-invites-panel');
  const agentsPanel = required<HTMLElement>('#workspace-admin-agents-panel');
  const workspacesPanel = required<HTMLElement>('#workspace-admin-workspaces-panel');
  const renameWorkspaceForm = required<HTMLFormElement>('#rename-workspace-form');
  const renameWorkspaceName = required<HTMLInputElement>('#rename-workspace-name');
  const renameWorkspaceSave = required<HTMLButtonElement>('#rename-workspace-save');
  const notificationsPanel = required<HTMLElement>('#workspace-admin-notifications-panel');
  const notificationsForm = required<HTMLFormElement>('#workspace-notifications-form');
  const notificationsEnabled = required<HTMLInputElement>('#workspace-notifications-enabled');
  const notificationsFrequency = required<HTMLSelectElement>('#workspace-notifications-frequency');
  const notificationsTimeZone = required<HTMLSelectElement>('#workspace-notifications-time-zone');
  const notificationsSave = required<HTMLButtonElement>('#workspace-notifications-save');
  const notificationTimeZoneChoices = new Set<string>();
  populateNotificationTimeZones();
  const membersList = required<HTMLUListElement>('#workspace-members-list');
  const membersEmpty = required<HTMLElement>('#workspace-members-empty');
  const invitesList = required<HTMLUListElement>('#workspace-invites-list');
  const invitesEmpty = required<HTMLElement>('#workspace-invites-empty');
  const inviteForm = required<HTMLFormElement>('#invite-form');
  const agentsList = required<HTMLUListElement>('#workspace-agents-list');
  const agentsEmpty = required<HTMLElement>('#workspace-agents-empty');
  const agentForm = required<HTMLFormElement>('#agent-form');
  const agentProjectOptions = required<HTMLElement>('#agent-project-options');
  const agentExpiresInDays = required<HTMLInputElement>('#agent-expires-in-days');
  const agentTokenDialog = required<HTMLDialogElement>('#workspace-agent-token-dialog');
  const agentTokenValue = required<HTMLElement>('#workspace-agent-token-value');
  const agentTokenCopy = required<HTMLButtonElement>('#workspace-agent-token-copy');
  const agentTokenClose = required<HTMLButtonElement>('#workspace-agent-token-close');
  const agentRevokeDialog = required<HTMLDialogElement>('#workspace-agent-revoke-dialog');
  const agentRevokeDescription = required<HTMLElement>('#workspace-agent-revoke-description');
  const agentRevokeCancel = required<HTMLButtonElement>('#workspace-agent-revoke-cancel');
  const agentRevokeConfirm = required<HTMLButtonElement>('#workspace-agent-revoke-confirm');
  const inviteRoleInput = required<HTMLSelectElement>('#invite-role');
  const inviteProjectSelection = required<HTMLElement>('#invite-project-selection');
  const inviteProjectOptions = required<HTMLElement>('#invite-project-options');
  const deactivationDialog = required<HTMLDialogElement>('#workspace-member-deactivation-dialog');
  const deactivationDescription = required<HTMLElement>('#workspace-member-deactivation-description');
  const deactivationCancel = required<HTMLButtonElement>('#workspace-member-deactivation-cancel');
  const deactivationConfirm = required<HTMLButtonElement>('#workspace-member-deactivation-confirm');
  const roleDialog = required<HTMLDialogElement>('#workspace-member-role-confirmation-dialog');
  const roleHeading = required<HTMLHeadingElement>('#workspace-member-role-heading');
  const roleDescription = required<HTMLElement>('#workspace-member-role-description');
  const roleCancel = required<HTMLButtonElement>('#workspace-member-role-cancel');
  const roleConfirm = required<HTMLButtonElement>('#workspace-member-role-confirm');
  const guestProjectsDialog = required<HTMLDialogElement>('#workspace-guest-projects-dialog');
  const guestProjectsDescription = required<HTMLElement>('#workspace-guest-projects-description');
  const guestProjectOptions = required<HTMLElement>('#workspace-guest-project-options');
  const guestProjectsEmpty = required<HTMLElement>('#workspace-guest-projects-empty');
  const guestProjectsStatus = required<HTMLElement>('#workspace-guest-projects-status');
  const guestProjectsCancel = required<HTMLButtonElement>('#workspace-guest-projects-cancel');
  const guestProjectsSave = required<HTMLButtonElement>('#workspace-guest-projects-save');
  const listeners = new AbortController();

  let workspaceAdminTab: WorkspaceAdminTab = 'members';
  let adminProjects: Project[] = [];
  let deactivationTarget: { member: WorkspaceMember; button: HTMLButtonElement } | null = null;
  let roleChangeTarget: {
    member: WorkspaceMember;
    role: Role;
    select: HTMLSelectElement;
    button: HTMLButtonElement;
  } | null = null;
  let guestProjectsTarget: { member: WorkspaceMember; button: HTMLButtonElement } | null = null;
  let agentRevokeTarget: { agent: AgentIdentity; button: HTMLButtonElement } | null = null;

  function required<T extends Element>(selector: string): T {
    const element = doc.querySelector<T>(selector);
    if (element === null) throw new Error(`Missing workspace administration element: ${selector}`);
    return element;
  }

  function switchTab(tab: WorkspaceAdminTab): void {
    if (tab === 'workspaces') renameWorkspaceName.value = options.getWorkspace()?.name ?? '';
    workspaceAdminTab = tab;
    const states: Array<[WorkspaceAdminTab, HTMLButtonElement, HTMLElement]> = [
      ['members', membersTab, membersPanel],
      ['invites', invitesTab, invitesPanel],
      ['agents', agentsTab, agentsPanel],
      ['workspaces', workspacesTab, workspacesPanel],
      ['notifications', notificationsTab, notificationsPanel],
    ];
    for (const [name, button, panel] of states) {
      const selected = name === tab;
      button.setAttribute('aria-selected', String(selected));
      button.tabIndex = selected ? 0 : -1;
      button.classList.toggle('is-active', selected);
      panel.hidden = !selected;
    }
    updatePanelTabIndex();
  }

  function currentTab(): WorkspaceAdminTab {
    return workspaceAdminTab;
  }

  function focusSelectedTab(): void {
    tabs.querySelector<HTMLButtonElement>('[role="tab"][aria-selected="true"]')?.focus();
  }

  function updatePanelTabIndex(): void {
    const panel = [membersPanel, invitesPanel, agentsPanel, workspacesPanel, notificationsPanel].find((candidate) => !candidate.hidden);
    if (panel === undefined) return;
    const hasFocusableContent = Array.from(panel.querySelectorAll<HTMLElement>(
      'a[href], button, input, select, textarea, [tabindex]',
    )).some((element) => element.tabIndex >= 0 && !element.matches(':disabled') && element.closest('[hidden]') === null);
    panel.tabIndex = hasFocusableContent ? -1 : 0;
  }

  async function load(): Promise<void> {
    if (options.getUser()?.role !== 'admin') return;
    membersList.replaceChildren();
    invitesList.replaceChildren();
    agentsList.replaceChildren();
    membersEmpty.textContent = 'Loading members…';
    invitesEmpty.textContent = 'Loading invitations…';
    agentsEmpty.textContent = 'Loading agents…';
    membersEmpty.hidden = false;
    invitesEmpty.hidden = false;
    agentsEmpty.hidden = false;
    try {
      const [members, invites, projects, agents, notificationSettings] = await Promise.all([
        request<{ users: WorkspaceMember[] }>('/users'),
        request<{ invites: WorkspaceInvite[] }>('/users/invites'),
        request<{ projects: Project[] }>('/projects'),
        request<{ agents: AgentIdentity[] }>('/agents'),
        request<{ settings: EmailNotificationSettings }>('/workspace/notifications'),
      ]);
      if (!options.isVisible()) return;
      adminProjects = projects.projects.filter((project) => project.status === 'active' || project.status === 'paused');
      renderMembers(members.users);
      renderInvites(invites.invites);
      renderInviteProjectOptions();
      renderAgentProjectOptions();
      renderAgents(agents.agents);
      renderNotificationSettings(notificationSettings.settings);
      updatePanelTabIndex();
    } catch (error) {
      membersEmpty.textContent = 'Could not load workspace members.';
      invitesEmpty.textContent = 'Could not load invitations.';
      agentsEmpty.textContent = 'Could not load agents.';
      options.report(error instanceof Error ? error.message : 'Could not load workspace administration.', true);
    }
  }

  function open(): void {
    switchTab(workspaceAdminTab);
    void load();
  }

  async function saveWorkspaceName(event: Event): Promise<void> {
    event.preventDefault();
    const user = options.getUser();
    const workspace = options.getWorkspace();
    if (user?.role !== 'admin' || workspace === undefined || renameWorkspaceSave.disabled) return;

    renameWorkspaceName.disabled = true;
    renameWorkspaceSave.disabled = true;
    try {
      const result = await request<{ workspace: Workspace }>(`/workspaces/${workspace.id}`, {
        method: 'PATCH',
        body: JSON.stringify({ name: renameWorkspaceName.value.trim() }),
      });
      options.onWorkspaceRenamed(result.workspace);
      if (options.getUser() === user) {
        renameWorkspaceName.value = result.workspace.name;
        options.report('Workspace renamed.');
      }
    } catch (error) {
      if (options.getUser() === user) {
        options.report(error instanceof Error ? error.message : 'Could not rename the workspace.', true);
      }
    } finally {
      renameWorkspaceName.disabled = false;
      renameWorkspaceSave.disabled = false;
    }
  }

  function renderNotificationSettings(settings: EmailNotificationSettings): void {
    notificationsEnabled.checked = settings.enabled;
    notificationsFrequency.value = settings.frequency;
    if (!notificationTimeZoneChoices.has(settings.time_zone)) populateNotificationTimeZones(settings.time_zone);
    notificationsTimeZone.value = notificationTimeZoneChoices.has(settings.time_zone) ? settings.time_zone : 'UTC';
  }

  function populateNotificationTimeZones(preferred?: string): void {
    const values = supportedTimeZones();
    if (preferred !== undefined && !values.includes(preferred) && isRecognizedTimeZone(preferred)) {
      values.push(preferred);
      values.sort((left, right) => left.localeCompare(right));
    }
    notificationTimeZoneChoices.clear();
    notificationsTimeZone.replaceChildren();
    const groups = new Map<string, HTMLOptGroupElement>();
    for (const timeZone of values) {
      const groupName = timeZone.includes('/') ? timeZone.split('/')[0] : 'Common';
      let group = groups.get(groupName);
      if (!group) {
        group = doc.createElement('optgroup');
        group.label = groupName;
        groups.set(groupName, group);
      }
      const option = doc.createElement('option');
      option.value = timeZone;
      option.textContent = timeZone;
      group.append(option);
      notificationTimeZoneChoices.add(timeZone);
    }
    notificationsTimeZone.append(...groups.values());
    notificationsTimeZone.value = preferred !== undefined && notificationTimeZoneChoices.has(preferred)
      ? preferred
      : 'UTC';
  }

  async function saveNotificationSettings(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (!notificationTimeZoneChoices.has(notificationsTimeZone.value)) {
      options.report('Choose a time zone from the list.', true);
      notificationsTimeZone.focus();
      return;
    }
    notificationsSave.disabled = true;
    try {
      const result = await request<{ settings: EmailNotificationSettings }>('/workspace/notifications', {
        method: 'PUT',
        body: JSON.stringify({
          enabled: notificationsEnabled.checked,
          frequency: notificationsFrequency.value,
          time_zone: notificationsTimeZone.value.trim(),
        }),
      });
      renderNotificationSettings(result.settings);
      options.report('Notification settings saved.');
    } catch (error) {
      options.report(error instanceof Error ? error.message : 'Could not save notification settings.', true);
    } finally {
      notificationsSave.disabled = false;
    }
  }

  function supportedTimeZones(): string[] {
    const values = Intl.supportedValuesOf?.('timeZone') ?? [
      'Africa/Cairo', 'America/Chicago', 'America/Denver', 'America/Los_Angeles',
      'America/New_York', 'America/Sao_Paulo', 'Asia/Dubai', 'Asia/Kolkata',
      'Asia/Seoul', 'Asia/Shanghai', 'Asia/Singapore', 'Asia/Tokyo', 'Australia/Sydney',
      'Europe/Berlin', 'Europe/Helsinki', 'Europe/London', 'Europe/Paris', 'Europe/Stockholm',
      'Pacific/Auckland',
    ];
    return [...new Set(['UTC', ...values])].sort((left, right) => left.localeCompare(right));
  }

  function isRecognizedTimeZone(value: string): boolean {
    try {
      new Intl.DateTimeFormat('en', { timeZone: value }).format();
      return true;
    } catch {
      return false;
    }
  }

  function renderMembers(members: readonly WorkspaceMember[]): void {
    membersList.replaceChildren();
    membersEmpty.hidden = members.length > 0;
    membersEmpty.textContent = 'No members yet.';
    const activeAdminCount = members.filter((member) => member.role === 'admin' && member.is_active).length;
    for (const member of members) {
      const item = doc.createElement('li');
      const label = doc.createElement('span');
      label.className = 'workspace-admin-member-identity';
      label.textContent = `${member.name} · ${member.email}${member.is_active ? '' : ' · inactive'}`;
      const roleControl = doc.createElement('div');
      roleControl.className = 'workspace-admin-role-control';
      const roleSelect = doc.createElement('select');
      roleSelect.setAttribute('aria-label', `Workspace role for ${member.name}`);
      roleSelect.dataset.memberId = String(member.id);
      roleSelect.dataset.memberAction = 'role';
      for (const role of ['admin', 'developer', 'guest'] as const) {
        const option = doc.createElement('option');
        option.value = role;
        option.textContent = role[0]!.toUpperCase() + role.slice(1);
        roleSelect.append(option);
      }
      roleSelect.value = member.role;
      const roleSaveButton = doc.createElement('button');
      roleSaveButton.type = 'button';
      roleSaveButton.className = 'button button-quiet';
      roleSaveButton.textContent = 'Save role';
      roleSaveButton.dataset.memberId = String(member.id);
      roleSaveButton.dataset.memberAction = 'save-role';
      const isSelf = member.id === options.getUser()?.id;
      const isLastActiveAdmin = member.is_active && member.role === 'admin' && activeAdminCount <= 1;
      roleSelect.disabled = isSelf || isLastActiveAdmin;
      if (isSelf) roleSelect.title = 'Ask another workspace admin to change your role.';
      else if (isLastActiveAdmin) roleSelect.title = 'At least one active workspace admin must remain.';
      const updateRoleSaveButton = (): void => {
        roleSaveButton.disabled = roleSelect.disabled || roleSelect.value === member.role;
      };
      roleSelect.addEventListener('change', updateRoleSaveButton, { signal: listeners.signal });
      updateRoleSaveButton();
      roleSaveButton.addEventListener('click', () => {
        if (roleSaveButton.disabled) return;
        const role = roleSelect.value as Role;
        if (role !== member.role && (role === 'admin' || member.role === 'admin')) {
          openRoleConfirmation(member, role, roleSelect, roleSaveButton);
        } else {
          void setMemberRole(member, role, roleSelect);
        }
      }, { signal: listeners.signal });
      roleControl.append(roleSelect, roleSaveButton);
      item.classList.add('workspace-admin-member-row');
      const actions = doc.createElement('div');
      actions.className = 'workspace-admin-member-actions';
      const resetLinkButton = doc.createElement('button');
      resetLinkButton.type = 'button';
      resetLinkButton.className = 'button button-quiet';
      resetLinkButton.textContent = 'Send recovery email';
      resetLinkButton.setAttribute('aria-label', `Send password recovery email to ${member.name}`);
      resetLinkButton.disabled = !member.is_active;
      resetLinkButton.addEventListener('click', () => void sendPasswordRecoveryEmail(member), { signal: listeners.signal });
      if (member.role === 'guest') {
        const manageProjectsButton = doc.createElement('button');
        manageProjectsButton.type = 'button';
        manageProjectsButton.className = 'button button-quiet';
        manageProjectsButton.textContent = 'Manage projects';
        manageProjectsButton.dataset.memberId = String(member.id);
        manageProjectsButton.dataset.memberAction = 'projects';
        manageProjectsButton.setAttribute('aria-label', `Manage project access for ${member.name}`);
        manageProjectsButton.addEventListener('click', () => void openGuestProjectAccess(member, manageProjectsButton), { signal: listeners.signal });
        actions.append(manageProjectsButton);
      }
      const statusButton = doc.createElement('button');
      statusButton.type = 'button';
      statusButton.className = member.is_active ? 'button button-quiet button-danger' : 'button button-quiet';
      statusButton.textContent = member.is_active ? 'Deactivate' : 'Reactivate';
      statusButton.dataset.memberId = String(member.id);
      statusButton.dataset.memberAction = 'status';
      statusButton.setAttribute('aria-label', `${member.is_active ? 'Deactivate' : 'Reactivate'} ${member.name} in this workspace`);
      const isLastAdmin = member.is_active && member.role === 'admin' && activeAdminCount <= 1;
      statusButton.disabled = member.is_active && (isSelf || isLastAdmin);
      if (isSelf) statusButton.title = 'Ask another workspace admin to deactivate your membership.';
      else if (isLastAdmin) statusButton.title = 'At least one active workspace admin must remain.';
      statusButton.addEventListener('click', () => {
        if (member.is_active) openDeactivationConfirmation(member, statusButton);
        else void setMemberActive(member, true);
      }, { signal: listeners.signal });
      actions.append(resetLinkButton, statusButton);
      const memberTools = doc.createElement('div');
      memberTools.className = 'workspace-admin-member-tools';
      memberTools.append(roleControl, actions);
      item.append(label, memberTools);
      membersList.append(item);
    }
  }

  function openDeactivationConfirmation(member: WorkspaceMember, button: HTMLButtonElement): void {
    deactivationTarget = { member, button };
    deactivationDescription.textContent = `${member.name} will lose access to this workspace and its projects. Existing browser sessions and API tokens for this workspace will be revoked.`;
    deactivationDialog.showModal();
    deactivationCancel.focus();
  }

  function closeDeactivationConfirmation(restoreFocus = true): void {
    if (deactivationDialog.open) deactivationDialog.close();
    const target = deactivationTarget;
    deactivationTarget = null;
    deactivationConfirm.disabled = false;
    if (restoreFocus && options.isVisible() && target?.button.isConnected && !target.button.disabled) target.button.focus();
  }

  async function setMemberActive(member: WorkspaceMember, isActive: boolean): Promise<void> {
    try {
      await request<{ user: WorkspaceMember }>(`/users/${member.id}/status`, {
        method: 'PATCH',
        body: JSON.stringify({ is_active: isActive }),
      });
      options.report(isActive ? `${member.name} reactivated in this workspace.` : `${member.name} deactivated from this workspace.`);
      await load();
      membersList.querySelector<HTMLButtonElement>(`button[data-member-id="${member.id}"][data-member-action="status"]`)?.focus();
    } catch (error) {
      options.report(error instanceof Error ? error.message : `Could not ${isActive ? 'reactivate' : 'deactivate'} the workspace member.`, true);
      if (options.isVisible()) membersList.querySelector<HTMLButtonElement>(`button[data-member-id="${member.id}"][data-member-action="status"]`)?.focus();
    }
  }

  function openRoleConfirmation(member: WorkspaceMember, role: Role, select: HTMLSelectElement, button: HTMLButtonElement): void {
    roleChangeTarget = { member, role, select, button };
    const roleLabel = role[0]!.toUpperCase() + role.slice(1);
    if (role === 'admin') {
      roleHeading.textContent = 'Grant admin access?';
      roleDescription.textContent = `${member.name} will gain workspace-wide administration access.`;
      roleConfirm.textContent = 'Grant admin access';
    } else {
      roleHeading.textContent = 'Remove admin access?';
      roleDescription.textContent = `${member.name} will lose workspace administration access and become a ${roleLabel}.`;
      roleConfirm.textContent = 'Change role';
    }
    roleDialog.showModal();
    roleCancel.focus();
  }

  function closeRoleConfirmation(restoreFocus = true): void {
    if (roleDialog.open) roleDialog.close();
    const target = roleChangeTarget;
    roleChangeTarget = null;
    roleConfirm.disabled = false;
    if (restoreFocus && options.isVisible() && target?.button.isConnected) target.button.focus();
  }

  async function setMemberRole(member: WorkspaceMember, role: Role, select: HTMLSelectElement): Promise<void> {
    try {
      await request<{ user: WorkspaceMember }>(`/users/${member.id}/role`, {
        method: 'PATCH',
        body: JSON.stringify({ role }),
      });
      options.report(`${member.name}'s role changed to ${role}. They may need to reload to see their updated controls.`);
      await load();
      membersList.querySelector<HTMLSelectElement>(`select[data-member-id="${member.id}"][data-member-action="role"]`)?.focus();
    } catch (error) {
      options.report(error instanceof Error ? error.message : `Could not change ${member.name}'s role.`, true);
      if (options.isVisible() && select.isConnected) select.focus();
    }
  }

  async function openGuestProjectAccess(member: WorkspaceMember, button: HTMLButtonElement): Promise<void> {
    guestProjectsTarget = { member, button };
    guestProjectsDescription.textContent = `Choose active or paused projects ${member.name} can access. Existing access to completed or archived projects can be removed.`;
    guestProjectOptions.replaceChildren();
    guestProjectsEmpty.hidden = true;
    guestProjectsStatus.textContent = 'Loading project access…';
    guestProjectsSave.disabled = true;
    guestProjectsDialog.showModal();
    guestProjectsCancel.focus();
    try {
      const result = await request<{
        project_ids: number[];
        projects: Array<Pick<Project, 'id' | 'name' | 'status'>>;
      }>(`/users/${member.id}/projects`);
      if (!guestProjectsDialog.open || guestProjectsTarget?.member.id !== member.id) return;
      guestProjectOptions.replaceChildren();
      guestProjectsStatus.textContent = '';
      guestProjectsEmpty.hidden = result.projects.length > 0;
      if (result.projects.length === 0) {
        guestProjectsEmpty.textContent = 'There are no active or paused projects. This guest will have no project access.';
      }
      for (const project of result.projects) {
        const label = doc.createElement('label');
        label.className = 'admin-project-option';
        const checkbox = doc.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.name = 'guest_project_ids';
        checkbox.value = String(project.id);
        checkbox.checked = result.project_ids.includes(project.id);
        const readOnly = project.status === 'completed' || project.status === 'archived';
        const description = readOnly ? `${project.name} (${project.status}; remove access only)` : project.name;
        label.append(checkbox, doc.createTextNode(description));
        guestProjectOptions.append(label);
      }
      const firstProjectCheckbox = guestProjectOptions.querySelector<HTMLInputElement>('input[type="checkbox"]');
      if (firstProjectCheckbox !== null && doc.activeElement === guestProjectsCancel) firstProjectCheckbox.focus();
      guestProjectsSave.disabled = false;
    } catch (error) {
      if (!guestProjectsDialog.open || guestProjectsTarget?.member.id !== member.id) return;
      options.report(error instanceof Error ? error.message : `Could not load ${member.name}'s project access.`, true);
      closeGuestProjectAccess();
    }
  }

  function closeGuestProjectAccess(restoreFocus = true): void {
    if (guestProjectsDialog.open) guestProjectsDialog.close();
    const target = guestProjectsTarget;
    guestProjectsTarget = null;
    guestProjectsSave.disabled = false;
    if (restoreFocus && options.isVisible() && target?.button.isConnected) target.button.focus();
  }

  async function saveGuestProjectAccess(): Promise<void> {
    const target = guestProjectsTarget;
    if (target === null) return;
    const projectIds = Array.from(guestProjectOptions.querySelectorAll<HTMLInputElement>(
      'input[name="guest_project_ids"]:checked',
    )).map((checkbox) => Number(checkbox.value));
    guestProjectsSave.disabled = true;
    guestProjectsStatus.textContent = 'Saving project access…';
    try {
      await request<{ project_ids: number[] }>(`/users/${target.member.id}/projects`, {
        method: 'PUT',
        body: JSON.stringify({ project_ids: projectIds }),
      });
      closeGuestProjectAccess(false);
      options.report(`${target.member.name}'s project access updated.`);
      if (options.isVisible() && target.button.isConnected) target.button.focus();
    } catch (error) {
      options.report(error instanceof Error ? error.message : `Could not update ${target.member.name}'s project access.`, true);
      guestProjectsStatus.textContent = 'The project access could not be saved. Review the selection and try again.';
      guestProjectsSave.disabled = false;
      guestProjectsSave.focus();
    }
  }

  function renderInvites(invites: readonly WorkspaceInvite[]): void {
    invitesList.replaceChildren();
    invitesEmpty.hidden = invites.length > 0;
    invitesEmpty.textContent = 'No pending invites.';
    for (const invite of invites) {
      const item = doc.createElement('li');
      item.className = 'workspace-invite-row';
      const details = doc.createElement('span');
      details.className = 'workspace-invite-details';
      details.textContent = `${invite.name} · ${invite.email} · ${invite.role} · Expires ${new Date(`${invite.expires_at}Z`).toLocaleDateString()}`;
      const actions = doc.createElement('div');
      actions.className = 'workspace-invite-actions';
      const resend = doc.createElement('button');
      resend.type = 'button';
      resend.className = 'button button-quiet';
      resend.textContent = 'Resend invite';
      resend.dataset.inviteId = String(invite.id);
      resend.dataset.inviteAction = 'resend';
      resend.addEventListener('click', () => void resendInvite(invite.id), { signal: listeners.signal });
      const revoke = doc.createElement('button');
      revoke.type = 'button';
      revoke.className = 'button button-quiet button-danger';
      revoke.textContent = 'Revoke';
      revoke.dataset.inviteId = String(invite.id);
      revoke.dataset.inviteAction = 'revoke';
      revoke.addEventListener('click', () => void revokeInvite(invite.id), { signal: listeners.signal });
      actions.append(resend, revoke);
      item.append(details, actions);
      invitesList.append(item);
    }
  }

  function renderInviteProjectOptions(): void {
    inviteProjectOptions.replaceChildren();
    for (const project of adminProjects) {
      const label = doc.createElement('label');
      label.className = 'admin-project-option';
      const checkbox = doc.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.name = 'project_ids';
      checkbox.value = String(project.id);
      label.append(checkbox, doc.createTextNode(project.name));
      inviteProjectOptions.append(label);
    }
    inviteProjectSelection.hidden = inviteRoleInput.value !== 'guest';
    if (adminProjects.length === 0) {
      const empty = doc.createElement('p');
      empty.className = 'panel-description';
      empty.textContent = 'Create a project before inviting a guest.';
      inviteProjectOptions.append(empty);
    }
  }

  function renderAgentProjectOptions(): void {
    agentProjectOptions.replaceChildren();
    for (const project of adminProjects) {
      const label = doc.createElement('label');
      label.className = 'admin-project-option';
      const checkbox = doc.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.name = 'project_ids';
      checkbox.value = String(project.id);
      label.append(checkbox, doc.createTextNode(project.name));
      agentProjectOptions.append(label);
    }
    if (adminProjects.length === 0) {
      const empty = doc.createElement('p');
      empty.className = 'panel-description';
      empty.textContent = 'Create an active or paused project before adding an agent.';
      agentProjectOptions.append(empty);
    }
  }

  function renderAgents(agents: readonly AgentIdentity[]): void {
    agentsList.replaceChildren();
    agentsEmpty.hidden = agents.length > 0;
    agentsEmpty.textContent = 'No agents yet.';
    for (const agent of agents) {
      const item = doc.createElement('li');
      item.className = 'workspace-agent-row';
      const identity = doc.createElement('span');
      identity.className = 'workspace-admin-member-identity';
      identity.textContent = `${agent.name} · ${agent.is_active ? 'Active' : 'Revoked'}`;
      const grants = doc.createElement('span');
      grants.className = 'workspace-agent-grants';
      const projectNames = agent.project_ids.map((id) => adminProjects.find((project) => project.id === id)?.name ?? `Project ${id}`);
      const capabilityNames: Record<AgentCapability, string> = {
        'issues.read': 'Read issues',
        'issues.comment': 'Post comments',
        'issues.status.update': 'Update status',
      };
      const capabilities = agent.capabilities.map((capability) => capabilityNames[capability]);
      grants.textContent = `Projects: ${projectNames.join(', ')} · Access: ${capabilities.join(', ')}`;
      const tokenInfo = doc.createElement('span');
      tokenInfo.className = 'workspace-agent-token-info';
      const expires = agent.token_expires_at ?? 'unknown';
      const lastUsed = agent.token_last_used_at ?? 'Never used';
      tokenInfo.textContent = `Token expires ${expires} · Last used ${lastUsed}`;
      item.append(identity, grants, tokenInfo);
      if (agent.is_active) {
        const actions = doc.createElement('div');
        actions.className = 'workspace-admin-member-actions';
        const rotate = doc.createElement('button');
        rotate.type = 'button';
        rotate.className = 'button button-quiet';
        rotate.textContent = 'Rotate token';
        rotate.addEventListener('click', () => void rotateAgentToken(agent), { signal: listeners.signal });
        const revoke = doc.createElement('button');
        revoke.type = 'button';
        revoke.className = 'button button-quiet button-danger';
        revoke.textContent = 'Revoke agent';
        revoke.addEventListener('click', () => openAgentRevokeConfirmation(agent, revoke), { signal: listeners.signal });
        actions.append(rotate, revoke);
        item.append(actions);
      }
      agentsList.append(item);
    }
  }

  function showAgentToken(token: string): void {
    agentTokenValue.textContent = token;
    agentTokenDialog.showModal();
    agentTokenClose.focus();
  }

  function closeAgentTokenDialog(): void {
    if (agentTokenDialog.open) agentTokenDialog.close();
    agentTokenValue.textContent = '';
  }

  function openAgentRevokeConfirmation(agent: AgentIdentity, button: HTMLButtonElement): void {
    agentRevokeTarget = { agent, button };
    agentRevokeDescription.textContent = `Revoke ${agent.name}? Its current token will stop working immediately. Create a replacement if this agent needs access again.`;
    agentRevokeDialog.showModal();
    agentRevokeCancel.focus();
  }

  function closeAgentRevokeConfirmation(restoreFocus = true): void {
    if (agentRevokeDialog.open) agentRevokeDialog.close();
    const target = agentRevokeTarget;
    agentRevokeTarget = null;
    if (restoreFocus && options.isVisible() && target?.button.isConnected) target.button.focus();
  }

  async function createAgent(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    const values = new FormData(agentForm);
    const name = String(values.get('name') ?? '').trim();
    const projectIds = values.getAll('project_ids').map(Number).filter((id) => Number.isSafeInteger(id) && id > 0);
    const capabilities = values.getAll('capabilities').map(String) as AgentCapability[];
    const expiresInDays = Number(values.get('expires_in_days') ?? 90);
    if (name.length < 2 || name.length > 120) {
      options.report('Agent name must be between 2 and 120 characters.', true);
      return;
    }
    if (projectIds.length === 0) {
      options.report('Choose at least one project for this agent.', true);
      agentProjectOptions.querySelector<HTMLInputElement>('input')?.focus();
      return;
    }
    const allowedCapabilities: AgentCapability[] = ['issues.read', 'issues.comment', 'issues.status.update'];
    if (capabilities.length === 0 || capabilities.some((capability) => !allowedCapabilities.includes(capability))) {
      options.report('Choose one or more supported agent capabilities.', true);
      return;
    }
    if (!Number.isInteger(expiresInDays) || expiresInDays < 1 || expiresInDays > 365) {
      options.report('Token lifetime must be between 1 and 365 days.', true);
      return;
    }
    try {
      const result = await request<{ agent: AgentIdentity; token: string }>('/agents', {
        method: 'POST',
        body: JSON.stringify({ name, project_ids: projectIds, capabilities, expires_in_days: expiresInDays }),
      });
      agentForm.reset();
      showAgentToken(result.token);
      options.report('Agent created. Copy its token now; Tangent will not show it again.');
      await load();
    } catch (error) {
      options.report(error instanceof Error ? error.message : 'Could not create the agent.', true);
    }
  }

  async function rotateAgentToken(agent: AgentIdentity): Promise<void> {
    const expiresInDays = Number(agentExpiresInDays.value || 90);
    if (!Number.isInteger(expiresInDays) || expiresInDays < 1 || expiresInDays > 365) {
      options.report('Token lifetime must be between 1 and 365 days.', true);
      agentExpiresInDays.focus();
      return;
    }
    try {
      const result = await request<{ token: string }>(`/agents/${agent.id}/tokens`, {
        method: 'POST',
        body: JSON.stringify({ expires_in_days: expiresInDays }),
      });
      showAgentToken(result.token);
      options.report(`Token rotated for ${agent.name}. Copy it now; Tangent will not show it again.`);
      await load();
    } catch (error) {
      options.report(error instanceof Error ? error.message : `Could not rotate ${agent.name}'s token.`, true);
    }
  }

  async function revokeAgent(): Promise<void> {
    const target = agentRevokeTarget;
    if (target === null) return;
    closeAgentRevokeConfirmation(false);
    try {
      await request(`/agents/${target.agent.id}`, { method: 'DELETE' });
      options.report(`${target.agent.name} revoked.`);
      await load();
      agentForm.querySelector<HTMLElement>('input')?.focus();
    } catch (error) {
      options.report(error instanceof Error ? error.message : `Could not revoke ${target.agent.name}.`, true);
    }
  }

  async function sendPasswordRecoveryEmail(member: WorkspaceMember): Promise<void> {
    try {
      await request<{ expires_at: string }>(`/users/${member.id}/password-reset`, {
        method: 'POST',
        body: JSON.stringify({}),
      });
      options.report(`Password recovery email sent to ${member.email}.`);
    } catch (error) {
      options.report(error instanceof Error ? error.message : 'Could not send the password recovery email.', true);
    }
  }

  async function resendInvite(inviteId: number): Promise<void> {
    try {
      const result = await request<{ invite: InviteDelivery }>(`/users/invites/${inviteId}/resend`, {
        method: 'POST',
        body: JSON.stringify({}),
      });
      options.report(`Invite resent to ${result.invite.email}. The previous link no longer works.`);
      await load();
    } catch (error) {
      options.report(error instanceof Error ? error.message : 'Could not resend the invite.', true);
    }
  }

  async function revokeInvite(inviteId: number): Promise<void> {
    try {
      await request(`/users/invites/${inviteId}`, { method: 'DELETE' });
      options.report('Invite revoked.');
      await load();
      const nextAction = invitesList.querySelector<HTMLButtonElement>('.workspace-invite-actions button')
        ?? inviteForm.querySelector<HTMLButtonElement>('button[type="submit"]');
      nextAction?.focus();
    } catch (error) {
      options.report(error instanceof Error ? error.message : 'Could not revoke the invite.', true);
    }
  }

  function hasOpenDialog(): boolean {
    return deactivationDialog.open || roleDialog.open || guestProjectsDialog.open
      || agentTokenDialog.open || agentRevokeDialog.open;
  }

  function closeOpenDialogs(): void {
    if (deactivationDialog.open) closeDeactivationConfirmation();
    if (roleDialog.open) closeRoleConfirmation();
    if (guestProjectsDialog.open) closeGuestProjectAccess();
    if (agentTokenDialog.open) closeAgentTokenDialog();
    if (agentRevokeDialog.open) closeAgentRevokeConfirmation();
  }

  function closeCurrentDialog(): boolean {
    if (deactivationDialog.open) closeDeactivationConfirmation();
    else if (roleDialog.open) closeRoleConfirmation();
    else if (guestProjectsDialog.open) closeGuestProjectAccess();
    else if (agentTokenDialog.open) closeAgentTokenDialog();
    else if (agentRevokeDialog.open) closeAgentRevokeConfirmation();
    else return false;
    return true;
  }

  membersTab.addEventListener('click', () => switchTab('members'), { signal: listeners.signal });
  invitesTab.addEventListener('click', () => switchTab('invites'), { signal: listeners.signal });
  agentsTab.addEventListener('click', () => switchTab('agents'), { signal: listeners.signal });
  workspacesTab.addEventListener('click', () => switchTab('workspaces'), { signal: listeners.signal });
  notificationsTab.addEventListener('click', () => switchTab('notifications'), { signal: listeners.signal });
  renameWorkspaceForm.addEventListener('submit', (event) => void saveWorkspaceName(event), { signal: listeners.signal });
  notificationsForm.addEventListener('submit', (event) => void saveNotificationSettings(event), { signal: listeners.signal });
  tabs.addEventListener('keydown', (event) => {
    const tabButtons = [membersTab, invitesTab, agentsTab, workspacesTab, notificationsTab];
    const names: WorkspaceAdminTab[] = ['members', 'invites', 'agents', 'workspaces', 'notifications'];
    const currentIndex = tabButtons.indexOf(event.target as HTMLButtonElement);
    if (currentIndex < 0 || event.altKey || event.ctrlKey || event.metaKey) return;
    let nextIndex: number;
    if (event.key === 'ArrowRight') nextIndex = (currentIndex + 1) % tabButtons.length;
    else if (event.key === 'ArrowLeft') nextIndex = (currentIndex - 1 + tabButtons.length) % tabButtons.length;
    else if (event.key === 'Home') nextIndex = 0;
    else if (event.key === 'End') nextIndex = tabButtons.length - 1;
    else return;
    event.preventDefault();
    event.stopPropagation();
    const nextTab = tabButtons[nextIndex];
    const nextName = names[nextIndex];
    if (nextTab !== undefined && nextName !== undefined) {
      switchTab(nextName);
      nextTab.focus();
    }
  }, { signal: listeners.signal });
  deactivationCancel.addEventListener('click', () => closeDeactivationConfirmation(), { signal: listeners.signal });
  deactivationDialog.addEventListener('cancel', (event) => {
    event.preventDefault();
    closeDeactivationConfirmation();
  }, { signal: listeners.signal });
  deactivationConfirm.addEventListener('click', () => {
    const target = deactivationTarget;
    if (target === null) return;
    closeDeactivationConfirmation(false);
    void setMemberActive(target.member, false);
  }, { signal: listeners.signal });
  roleCancel.addEventListener('click', () => closeRoleConfirmation(), { signal: listeners.signal });
  roleDialog.addEventListener('cancel', (event) => {
    event.preventDefault();
    closeRoleConfirmation();
  }, { signal: listeners.signal });
  roleConfirm.addEventListener('click', () => {
    const target = roleChangeTarget;
    if (target === null) return;
    closeRoleConfirmation(false);
    void setMemberRole(target.member, target.role, target.select);
  }, { signal: listeners.signal });
  guestProjectsCancel.addEventListener('click', () => closeGuestProjectAccess(), { signal: listeners.signal });
  guestProjectsDialog.addEventListener('cancel', (event) => {
    event.preventDefault();
    closeGuestProjectAccess();
  }, { signal: listeners.signal });
  guestProjectsSave.addEventListener('click', () => void saveGuestProjectAccess(), { signal: listeners.signal });
  agentTokenClose.addEventListener('click', closeAgentTokenDialog, { signal: listeners.signal });
  agentTokenDialog.addEventListener('cancel', (event) => {
    event.preventDefault();
    closeAgentTokenDialog();
  }, { signal: listeners.signal });
  agentTokenCopy.addEventListener('click', async () => {
    try {
      if (navigator.clipboard === undefined) throw new Error('Clipboard access is unavailable in this browser.');
      await navigator.clipboard.writeText(agentTokenValue.textContent ?? '');
      options.report('Agent token copied.');
    } catch (error) {
      options.report(error instanceof Error ? error.message : 'Could not copy the agent token.', true);
    }
  }, { signal: listeners.signal });
  agentRevokeCancel.addEventListener('click', () => closeAgentRevokeConfirmation(), { signal: listeners.signal });
  agentRevokeDialog.addEventListener('cancel', (event) => {
    event.preventDefault();
    closeAgentRevokeConfirmation();
  }, { signal: listeners.signal });
  agentRevokeConfirm.addEventListener('click', () => void revokeAgent(), { signal: listeners.signal });
  agentForm.addEventListener('submit', (event) => void createAgent(event), { signal: listeners.signal });
  inviteRoleInput.addEventListener('change', () => {
    inviteProjectSelection.hidden = inviteRoleInput.value !== 'guest';
  }, { signal: listeners.signal });
  inviteForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const values = new FormData(inviteForm);
    const role = values.get('role') === 'guest' ? 'guest' : 'developer';
    const projectIds = values.getAll('project_ids').map(Number).filter(Number.isSafeInteger);
    if (role === 'guest' && projectIds.length === 0) {
      options.report('Choose at least one project for a guest invite.', true);
      inviteProjectOptions.querySelector<HTMLInputElement>('input')?.focus();
      return;
    }
    try {
      const result = await request<{ invite: InviteDelivery }>('/users/invites', {
        method: 'POST',
        body: JSON.stringify({
          name: values.get('name'),
          email: values.get('email'),
          role,
          project_ids: role === 'guest' ? projectIds : [],
        }),
      });
      inviteForm.reset();
      inviteProjectSelection.hidden = true;
      options.report(`Invitation sent to ${result.invite.email}.`);
      await load();
    } catch (error) {
      options.report(error instanceof Error ? error.message : 'Could not send the invitation email.', true);
    }
  }, { signal: listeners.signal });

  return {
    open,
    load,
    switchTab,
    currentTab,
    focusSelectedTab,
    hasOpenDialog,
    closeOpenDialogs,
    closeCurrentDialog,
    dispose: () => listeners.abort(),
  };
}
