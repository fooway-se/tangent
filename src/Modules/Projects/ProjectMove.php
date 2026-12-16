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

    public function destinations(AuthenticatedUser $user, int $projectId): array
    {
        $this->requireProjectAdmin($user);
        $this->findProject($user->workspaceId, $projectId);
        return array_values(array_filter(
            $this->workspaces->listForAccount($user->accountId),
            static fn (array $workspace): bool => $workspace['id'] !== $user->workspaceId && $workspace['role'] === 'admin',
        ));
    }

    public function move(AuthenticatedUser $user, int $projectId, mixed $destinationId): array
    {
        $this->requireProjectAdmin($user);
        $sourceId = $user->workspaceId;
        if (!is_int($destinationId) || $destinationId < 1 || $destinationId === $sourceId) {
            throw new ApiException(422, 'validation_failed', 'Choose a different destination workspace.');
        }
        $this->requireDestinationAdmin($user, $destinationId);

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
            $this->requireDestinationAdmin($user, $destinationId, forUpdate: true);
            $source = $this->workspaces->findForAccount($sourceId, $user->accountId, forUpdate: true);
            $this->requireProjectAdmin($user, $source['role'] ?? '');
            $project = $this->findProject($sourceId, $projectId, forUpdate: true);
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
                [$row] = $snapshot->rows('projects');
                foreach (array_keys($row) as $column) {
                    if (str_starts_with($column, 'github_')) $row[$column] = null;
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
            $this->realtime->notifyWorkspace($destinationId);

            $moved = $this->findProject($destinationId, $projectId);
            if ($ownsTransaction) $this->pdo->commit();
            else $this->pdo->exec('RELEASE SAVEPOINT project_move');
            return $moved;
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

    private function findProject(int $workspaceId, int $projectId, bool $forUpdate = false): array
    {
        $project = $this->projects->find($workspaceId, $projectId, $forUpdate);
        if ($project === null) throw new ApiException(404, 'not_found', 'The project was not found.');
        return $project;
    }

    private function requireProjectAdmin(AuthenticatedUser $user, ?string $currentRole = null): void
    {
        if (!Permissions::can($user, 'projects.move', ['role' => $currentRole ?? $user->role])) {
            throw new ApiException(403, 'forbidden', 'Moving a project requires an active admin membership in both workspaces.');
        }
    }

    private function requireDestinationAdmin(AuthenticatedUser $user, int $destinationId, bool $forUpdate = false): void
    {
        $destination = $this->workspaces->findForAccount($destinationId, $user->accountId, $forUpdate);
        $this->requireProjectAdmin($user, $destination['role'] ?? '');
    }
}
