<?php

declare(strict_types=1);

namespace Tangent\Modules\Projects;

use PDO;
use Throwable;
use Tangent\Core\ApiException;
use Tangent\Core\AuthenticatedUser;
use Tangent\Core\Permissions;
use Tangent\Modules\Chat\ChatRepository;
use Tangent\Modules\Issues\IssueDiscussionRepository;
use Tangent\Modules\Issues\IssueRepository;

final class ProjectDeletion
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ProjectRepository $projects,
    ) {
    }

    /** @return array{id: int, name: string, purge_after: string} */
    public function schedule(AuthenticatedUser $user, int $projectId, mixed $name): array
    {
        $this->requirePermission($user, 'projects.delete');
        return $this->transaction(function () use ($user, $projectId, $name): array {
            $project = $this->projects->find($user->workspaceId, $projectId, forUpdate: true);
            if ($project === null) {
                throw new ApiException(404, 'not_found', 'The project was not found.');
            }
            if ($name !== $project['name']) {
                throw new ApiException(422, 'validation_failed', 'Type the project name exactly to confirm deletion.');
            }

            return [
                'id' => $projectId,
                'name' => $project['name'],
                'purge_after' => $this->projects->scheduleDeletion($user->workspaceId, $projectId),
            ];
        });
    }

    /**
     * @return list<array{id: int, name: string, purge_after: string}>
     */
    public function list(AuthenticatedUser $user): array
    {
        $this->requirePermission($user, 'projects.restore');
        return $this->projects->listDeleted($user->workspaceId);
    }

    public function restore(AuthenticatedUser $user, int $projectId): void
    {
        $this->requirePermission($user, 'projects.restore');
        if (!$this->projects->restoreDeleted($user->workspaceId, $projectId)) {
            throw new ApiException(404, 'not_found', 'This project is no longer available for recovery.');
        }
    }

    public function purgeExpired(): int
    {
        $chat = new ChatRepository($this->pdo);
        $discussions = new IssueDiscussionRepository($this->pdo);
        $issues = new IssueRepository($this->pdo);
        $purged = 0;
        foreach ($this->projects->expiredDeletions() as $project) {
            $workspaceId = (int) $project['workspace_id'];
            $id = (int) $project['id'];
            $purged += (int) $this->transaction(function () use ($workspaceId, $id, $chat, $discussions, $issues): bool {
                if (!$this->projects->lockExpiredDeletion($workspaceId, $id)) return false;

                $discussions->flattenProjectThreads($workspaceId, $id);
                $issues->deleteForProject($workspaceId, $id);
                $chat->flattenProjectThreads($workspaceId, $id);
                $this->projects->purgeDeleted($workspaceId, $id);
                return true;
            });
        }
        return $purged;
    }

    private function requirePermission(AuthenticatedUser $user, string $action): void
    {
        if (!Permissions::can($user, $action)) {
            throw new ApiException(403, 'forbidden', 'Project deletion and recovery require a workspace admin browser session.');
        }
    }

    private function transaction(callable $work): mixed
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $result = $work();
            if ($ownsTransaction) $this->pdo->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }
}
