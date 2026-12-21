<?php

declare(strict_types=1);

namespace Tangent\Modules\Projects;

use PDO;

/**
 * @phpstan-type MilestoneDbRow array{id: mixed, workspace_id: mixed, project_id: mixed, name: string, due_date: string|null, archived_at: string|null, created_at: string}
 * @phpstan-type Milestone array{id: int, workspace_id: int, project_id: int, name: string, due_date: string|null, archived_at: string|null, created_at: string}
 */
final class MilestoneRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<Milestone> */
    public function list(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, workspace_id, project_id, name, due_date, archived_at, created_at FROM milestones
             WHERE workspace_id = :workspace_id AND project_id = :project_id
             ORDER BY archived_at IS NOT NULL, due_date IS NULL, due_date, name, id'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        /** @var list<MilestoneDbRow> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::normalize(...), $rows);
    }

    /** @return Milestone|null */
    public function find(int $workspaceId, int $projectId, int $milestoneId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, workspace_id, project_id, name, due_date, archived_at, created_at FROM milestones
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND id = :id LIMIT 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId, 'id' => $milestoneId]);
        /** @var MilestoneDbRow|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::normalize($row);
    }

    /** @return Milestone|null */
    public function findForUpdate(int $workspaceId, int $projectId, int $milestoneId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, workspace_id, project_id, name, due_date, archived_at, created_at FROM milestones
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND id = :id LIMIT 1 FOR UPDATE'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId, 'id' => $milestoneId]);
        /** @var MilestoneDbRow|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::normalize($row);
    }

    /**
     * @return array{}|array{id: int, workspace_id: int, project_id: int, name: string, due_date: string|null, archived_at: string|null, created_at: string}
     */
    public function create(int $workspaceId, int $projectId, string $name, ?string $dueDate): array
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO milestones (workspace_id, project_id, name, due_date)
             VALUES (:workspace_id, :project_id, :name, :due_date)'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId, 'name' => $name, 'due_date' => $dueDate]);
        return $this->find($workspaceId, $projectId, (int) $this->pdo->lastInsertId()) ?? [];
    }

    public function update(int $workspaceId, int $projectId, int $milestoneId, string $name, ?string $dueDate): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE milestones SET name = :name, due_date = :due_date
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND id = :id'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'id' => $milestoneId,
            'name' => $name,
            'due_date' => $dueDate,
        ]);
    }

    public function setArchived(int $workspaceId, int $projectId, int $milestoneId, bool $archived): void
    {
        $statement = $this->pdo->prepare(
            $archived
                ? 'UPDATE milestones SET archived_at = COALESCE(archived_at, CURRENT_TIMESTAMP)
                   WHERE workspace_id = :workspace_id AND project_id = :project_id AND id = :id'
                : 'UPDATE milestones SET archived_at = NULL
                   WHERE workspace_id = :workspace_id AND project_id = :project_id AND id = :id'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId, 'id' => $milestoneId]);
    }

    public function delete(int $workspaceId, int $projectId, int $milestoneId): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM milestones WHERE workspace_id = :workspace_id AND project_id = :project_id AND id = :id'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId, 'id' => $milestoneId]);
    }

    /**
     * @param MilestoneDbRow $row
     * @return Milestone
     */
    private static function normalize(array $row): array
    {
        foreach (['id', 'workspace_id', 'project_id'] as $field) $row[$field] = (int) $row[$field];
        return $row;
    }
}
