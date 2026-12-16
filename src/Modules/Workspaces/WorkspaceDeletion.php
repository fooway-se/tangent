<?php

declare(strict_types=1);

namespace Tangent\Modules\Workspaces;

use PDO;
use Throwable;
use Tangent\Core\ApiException;
use Tangent\Core\AuthenticatedUser;
use Tangent\Core\Permissions;
use Tangent\Modules\Agents\AgentRepository;
use Tangent\Modules\Auth\CredentialTokenRepository;
use Tangent\Modules\Auth\PasswordSecurity;
use Tangent\Modules\Auth\RateLimiter;
use Tangent\Modules\Auth\TokenRepository;
use Tangent\Modules\Auth\UserRepository;
use Tangent\Modules\Chat\ChatRepository;
use Tangent\Modules\GitHub\GitHubInstallationRepository;
use Tangent\Modules\Projects\ProjectMove;
use Tangent\Modules\Projects\ProjectRepository;

final class WorkspaceDeletion
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly WorkspaceRepository $workspaces,
        private readonly ProjectRepository $projects,
    ) {
    }

    public function schedule(
        AuthenticatedUser $user,
        int $workspaceId,
        mixed $name,
        ProjectMove $projectMove,
        mixed $destinationId = null,
    ): array {
        if (!Permissions::can($user, 'workspaces.delete', ['workspace_id' => $workspaceId])) {
            throw new ApiException(403, 'forbidden', 'Only a workspace admin can delete the active workspace from a browser session.');
        }

        return $this->transaction(function () use ($user, $workspaceId, $name, $projectMove, $destinationId): array {
            $lockedWorkspaces = $this->workspaces->lockDeletionWorkspaces($user->accountId, $workspaceId);
            $state = $lockedWorkspaces[$workspaceId];
            $workspace = $this->workspaces->findForAccount($workspaceId, $user->accountId, forUpdate: true);
            if ($state === null || $workspace === null) {
                throw new ApiException(404, 'not_found', 'The workspace was not found.');
            }
            if (!Permissions::can($user, 'workspaces.restore', $workspace)) {
                throw new ApiException(403, 'forbidden', 'Only a workspace admin can delete this workspace.');
            }
            if ($name !== $state['name']) {
                throw new ApiException(422, 'validation_failed', 'Type the workspace name exactly to confirm deletion.');
            }
            if ($destinationId !== null) {
                if (!is_int($destinationId) || $destinationId < 1 || $destinationId === $workspaceId) {
                    throw new ApiException(422, 'validation_failed', 'Choose a different destination workspace.');
                }
                // The destination must be among the workspace rows already locked in ID order.
                if (!isset($lockedWorkspaces[$destinationId])) {
                    throw new ApiException(403, 'forbidden', 'Moving projects requires an active admin membership in both workspaces.');
                }
                $projectMove->moveAll($user, $destinationId, requireEmptySource: true);
            }
            if ($this->projects->hasAnyForUpdate($workspaceId)) {
                throw new ApiException(409, 'workspace_has_projects', 'Workspaces that contain projects cannot be deleted. Archived projects count.');
            }

            foreach ($lockedWorkspaces as $id => $state) {
                if ($id === $workspaceId || $state === null || $state['purge_after'] !== null) continue;
                $membership = $this->workspaces->findForAccount($id, $user->accountId, forUpdate: true);
                if (($membership['role'] ?? null) === 'admin') {
                    return [...$workspace, 'purge_after' => $this->workspaces->setPurgeDeadline($workspaceId)];
                }
            }
            throw new ApiException(
                409,
                'workspace_requires_another_admin_workspace',
                'You must be an admin of another active workspace to delete this one.',
            );
        });
    }

    public function list(AuthenticatedUser $user): array
    {
        if ($user->authenticationMethod !== 'cookie' || !Permissions::can($user, 'workspaces.list')) {
            throw new ApiException(403, 'forbidden', 'Workspace recovery requires a browser session.');
        }
        return $this->workspaces->deletedForAccount($user->accountId);
    }

    public function restore(AuthenticatedUser $user, int $workspaceId): array
    {
        return $this->transaction(function () use ($user, $workspaceId): array {
            $this->workspaces->stateForUpdate($workspaceId);
            foreach ($this->list($user) as $workspace) {
                if ($workspace['id'] === $workspaceId && Permissions::can($user, 'workspaces.restore', $workspace)
                    && $this->workspaces->clearPurgeDeadline($workspaceId)) {
                    unset($workspace['purge_after']);
                    return $workspace;
                }
            }
            throw new ApiException(404, 'not_found', 'This workspace is no longer available for recovery.');
        });
    }

    public function purgeExpired(): int
    {
        $tokens = new TokenRepository($this->pdo);
        $credentials = new CredentialTokenRepository($this->pdo);
        $chat = new ChatRepository($this->pdo);
        $github = new GitHubInstallationRepository($this->pdo);
        $agents = new AgentRepository($this->pdo);
        $users = new UserRepository($this->pdo, new PasswordSecurity());
        $rateLimiter = new RateLimiter($this->pdo);
        $purged = 0;
        foreach ($this->workspaces->expiredIds() as $id) {
            $purged += (int) $this->transaction(function () use ($id, $tokens, $credentials, $chat, $github, $agents, $users, $rateLimiter): bool {
                $state = $this->workspaces->stateForUpdate($id);
                if ($state === null || !(bool) $state['purge_due'] || $this->projects->hasAnyForUpdate($id)) {
                    return false;
                }

                $tokens->deleteForWorkspace($id);
                $credentials->deleteForWorkspace($id);
                $chat->deleteForWorkspace($id);
                $github->deleteForWorkspace($id);
                $agents->deleteForWorkspace($id);
                $users->deleteMembershipsForWorkspace($id);
                $rateLimiter->deleteForWorkspace($id);
                if (!$this->workspaces->deleteExpired($id)) {
                    throw new \RuntimeException('Workspace deletion deadline changed during purge.');
                }
                return true;
            });
        }
        return $purged;
    }

    private function transaction(callable $work): mixed
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        else $this->pdo->exec('SAVEPOINT workspace_deletion');
        try {
            $result = $work();
            if ($ownsTransaction) $this->pdo->commit();
            else $this->pdo->exec('RELEASE SAVEPOINT workspace_deletion');
            return $result;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                if ($ownsTransaction) $this->pdo->rollBack();
                else $this->pdo->exec('ROLLBACK TO SAVEPOINT workspace_deletion');
            }
            throw $exception;
        }
    }
}
