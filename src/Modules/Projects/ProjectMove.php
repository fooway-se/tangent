<?php

declare(strict_types=1);

namespace Tangent\Modules\Projects;

use PDO;
use PDOException;
use Throwable;
use Tangent\Core\ApiException;
use Tangent\Core\AuthenticatedUser;
use Tangent\Core\Permissions;
use Tangent\Core\WorkspaceRealtimeFeed;
use Tangent\Modules\Agents\AgentRepository;
use Tangent\Modules\Auth\UserRepository;
use Tangent\Modules\Chat\ChatRepository;
use Tangent\Modules\GitHub\GitHubService;
use Tangent\Modules\Issues\IssueDiscussionRepository;
use Tangent\Modules\Issues\IssueRepository;
use Tangent\Modules\Workspaces\WorkspaceRepository;

/** @phpstan-import-type Project from ProjectRepository */
final class ProjectMove
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ProjectRepository $projects,
        private readonly WorkspaceRepository $workspaces,
        private readonly UserRepository $users,
        private readonly ChatRepository $chat,
        private readonly IssueRepository $issues,
        private readonly IssueDiscussionRepository $discussions,
        private readonly AgentRepository $agents,
        private readonly GitHubService $github,
        private readonly WorkspaceRealtimeFeed $realtime,
    ) {
    }

    /**
     * @return list<array{id: int, name: string, slug: string, role: string}>
     */
    public function destinations(AuthenticatedUser $user, int $projectId): array
    {
        $this->requireProjectAdmin($user);
        $this->findProject($user->workspaceId, $projectId);
        return $this->eligibleDestinations($user);
    }

    /**
     * @return array{workspaces: list<array{id: int, name: string, slug: string, role: string}>, project_count: int<0, max>, pending_deletion_count: int}
     */
    public function bulkPreview(AuthenticatedUser $user): array
    {
        $this->requireProjectAdmin($user);
        $projects = $this->projects->moveInventory($user->workspaceId);
        return [
            'workspaces' => $this->eligibleDestinations($user),
            'project_count' => count($projects['movable']),
            'pending_deletion_count' => $projects['pending_deletion_count'],
        ];
    }

    /** @return array{moved_count: int, pending_deletion_count: int, moved_project_ids: list<int>} */
    public function moveAll(AuthenticatedUser $user, mixed $destinationId, bool $requireEmptySource = false): array
    {
        $this->requireProjectAdmin($user);
        return $this->withLockedDestination($user, $user->workspaceId, $destinationId, function (int $sourceId, int $targetId) use ($requireEmptySource): array {
            $inventory = $this->projects->moveInventory($sourceId, forUpdate: true);
            if ($requireEmptySource && $inventory['pending_deletion_count'] > 0) {
                throw new ApiException(
                    409,
                    'project_move_pending_deletion',
                    'Projects pending deletion still block workspace deletion. Restore them or wait for permanent cleanup.',
                );
            }
            foreach ($inventory['movable'] as $project) {
                try {
                    $this->transfer($sourceId, $targetId, $this->findProject($sourceId, $project['id'], forUpdate: true));
                } catch (ApiException $error) {
                    throw new ApiException(
                        $error->status,
                        $error->apiCode,
                        sprintf('Could not move “%s”. %s No projects were moved.', $project['name'], $error->getMessage()),
                    );
                }
            }
            if ($inventory['movable'] !== []) $this->realtime->notifyWorkspace($targetId);
            return [
                'moved_count' => count($inventory['movable']),
                'pending_deletion_count' => $inventory['pending_deletion_count'],
                'moved_project_ids' => array_column($inventory['movable'], 'id'),
            ];
        });
    }

    /** @return Project */
    public function move(AuthenticatedUser $user, int $projectId, mixed $destinationId): array
    {
        $this->requireProjectAdmin($user);
        return $this->withLockedDestination($user, $user->workspaceId, $destinationId, function (int $sourceId, int $targetId) use ($projectId): array {
            $project = $this->findProject($sourceId, $projectId, forUpdate: true);
            $this->transfer($sourceId, $targetId, $project);
            $this->realtime->notifyWorkspace($targetId);
            return $this->findProject($targetId, $projectId);
        });
    }

    /** @param list<int> $projectIds */
    public function returnProjects(AuthenticatedUser $user, int $sourceId, int $destinationId, array $projectIds): int
    {
        $result = $this->withLockedDestination($user, $sourceId, $destinationId, function (int $source, int $target) use ($projectIds, $user): array {
            $count = 0;
            foreach ($projectIds as $projectId) {
                $project = $this->projects->find($source, $projectId, forUpdate: true);
                if ($project === null) continue;
                $this->transfer($source, $target, $project);
                $count++;
            }
            if ($count === 0) {
                throw new ApiException(409, 'workspace_projects_unavailable', 'No projects from this deletion are available to move back. You can still restore the workspace.');
            }
            foreach ([$source, $target] as $workspaceId) {
                if ($workspaceId !== $user->workspaceId) $this->realtime->notifyWorkspace($workspaceId);
            }
            return ['moved_count' => $count];
        });
        return $result['moved_count'];
    }

    /**
     * @template T of array
     * @param callable(int, int): T $work
     * @return T
     */
    private function withLockedDestination(AuthenticatedUser $user, int $sourceId, mixed $destinationId, callable $work): array
    {
        if (!is_int($destinationId) || $destinationId < 1 || $destinationId === $sourceId) {
            throw new ApiException(422, 'validation_failed', 'Choose a different destination workspace.');
        }
        $this->requireTransferAdmins($user, $sourceId, $destinationId);

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT project_move');
        }
        try {
            // Use one lock order for project moves and workspace deletion scheduling.
            foreach ([min($sourceId, $destinationId), max($sourceId, $destinationId)] as $workspaceId) {
                $this->workspaces->stateForUpdate($workspaceId);
            }
            $this->requireTransferAdmins($user, $sourceId, $destinationId, forUpdate: true);
            $result = $work($sourceId, $destinationId);
            if ($ownsTransaction) $this->pdo->commit();
            else $this->pdo->exec('RELEASE SAVEPOINT project_move');
            return $result;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                if ($ownsTransaction) $this->pdo->rollBack();
                else $this->pdo->exec('ROLLBACK TO SAVEPOINT project_move');
            }
            if ($exception instanceof PDOException && in_array($exception->getCode(), ['23000', '40001'], true)) {
                throw new ApiException(409, 'project_move_conflict', 'A destination record conflicts with this project or changed during the move. No project data was moved.');
            }
            throw $exception;
        }
    }

    /** @param Project $project */
    private function transfer(int $sourceId, int $destinationId, array $project): void
    {
        $projectId = $project['id'];
        if ($this->projects->hasSlug($destinationId, $project['slug'])) {
            throw new ApiException(409, 'project_slug_taken', 'The destination already has a project with this name.');
        }
        if ($this->issues->hasCrossProjectLinks($sourceId, $projectId)) {
            throw new ApiException(409, 'project_move_cross_project_links', 'Resolve this project’s links to issues, milestones, or messages outside the project before moving it.');
        }

        $snapshot = new ProjectTransferSnapshot($this->pdo, $sourceId, $projectId, $destinationId);
        $this->projects->captureForMove($snapshot);
        $this->chat->captureForMove($snapshot);
        $this->issues->captureForMove($snapshot);
        $this->discussions->captureForMove($snapshot);
        $keepGitHub = $this->github->captureForMove($snapshot, $destinationId, $project['github_repository']);
        if (!$keepGitHub) {
            /** @var non-empty-list<array<string, mixed>> $projectRows */
            $projectRows = $snapshot->rows('projects');
            [$row] = $projectRows;
            foreach (array_keys($row) as $column) {
                if (str_starts_with((string) $column, 'github_')) $row[$column] = null;
            }
            $snapshot->replaceRows('projects', [$row]);
        }
        $snapshot->remapPrincipals($this->users, $this->agents);
        $this->chat->rebaseMovedMessages($snapshot, $destinationId);

        // Remove and reinstall the same project-owned IDs within one transaction.
        $this->discussions->flattenProjectThreads($sourceId, $projectId);
        $this->issues->deleteForProject($sourceId, $projectId);
        $this->chat->flattenProjectThreads($sourceId, $projectId);
        $this->projects->removeMovedProject($sourceId, $projectId);
        $snapshot->insertAtDestination();
    }

    /** @return Project */
    private function findProject(int $workspaceId, int $projectId, bool $forUpdate = false): array
    {
        $project = $this->projects->find($workspaceId, $projectId, $forUpdate);
        if ($project === null) throw new ApiException(404, 'not_found', 'The project was not found.');
        return $project;
    }

    /**
     * @return list<array{id: int, name: string, slug: string, role: string}>
     */
    private function eligibleDestinations(AuthenticatedUser $user): array
    {
        return array_values(array_filter(
            $this->workspaces->listForAccount($user->accountId),
            static fn (array $workspace): bool => $workspace['id'] !== $user->workspaceId && $workspace['role'] === 'admin',
        ));
    }

    private function requireProjectAdmin(AuthenticatedUser $user): void
    {
        if (!Permissions::can($user, 'projects.move', ['role' => $user->role])) {
            throw new ApiException(403, 'forbidden', 'Moving a project requires an active admin membership in both workspaces.');
        }
    }

    private function requireTransferAdmins(AuthenticatedUser $user, int $sourceId, int $destinationId, bool $forUpdate = false): void
    {
        $source = $this->workspaces->findForAccount($sourceId, $user->accountId, $forUpdate);
        $destination = $this->workspaces->findForAccount($destinationId, $user->accountId, $forUpdate);
        if (!Permissions::can($user, 'projects.move', [
            'source_role' => $source['role'] ?? '',
            'role' => $destination['role'] ?? '',
        ])) {
            throw new ApiException(403, 'forbidden', 'Moving projects requires an active admin membership in both workspaces.');
        }
    }
}
