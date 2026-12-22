<?php

declare(strict_types=1);

namespace Tangent\Modules\Workspaces;

use PDO;

/**
 * @phpstan-type Workspace array{id: int, name: string, slug: string, role: string}
 * @phpstan-type CreatedWorkspace array{id: int, name: string, slug: string}
 * @phpstan-type WorkspaceState array{name: string, purge_after: string|null, purge_due: mixed}
 * @phpstan-type AccountWorkspaceRow array{id: mixed, name: mixed, slug: mixed, role: mixed, purge_after?: mixed}
 * @phpstan-type DeletedWorkspace array{id: int, name: string, slug: string, role: string, purge_after: string}
 * @phpstan-type DeletionProjectMove array{destination_id: int, project_ids: list<int>}
 */
final class WorkspaceRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<int> */
    public function ids(): array
    {
        $statement = $this->pdo->prepare('SELECT id FROM workspaces WHERE purge_after IS NULL ORDER BY id');
        $statement->execute();
        /** @var list<mixed> $ids */
        $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
        return array_map('intval', $ids);
    }

    public function name(int $workspaceId): ?string
    {
        $statement = $this->pdo->prepare('SELECT name FROM workspaces WHERE id = :workspace_id LIMIT 1');
        $statement->execute(['workspace_id' => $workspaceId]);
        $name = $statement->fetchColumn();
        return $name === false ? null : (string) $name;
    }

    /** @return list<array{id: int, email: string}> */
    public function activeAdmins(int $workspaceId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT users.id, user_accounts.email
             FROM users
             INNER JOIN user_accounts ON user_accounts.id = users.account_id
             WHERE users.workspace_id = :workspace_id AND users.role = 'admin' AND users.is_active = 1
             ORDER BY users.id"
        );
        $statement->execute(['workspace_id' => $workspaceId]);
        /** @var list<array{id: mixed, email: mixed}> $admins */
        $admins = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $admin): array => [
            'id' => (int) $admin['id'],
            'email' => (string) $admin['email'],
        ], $admins);
    }

    /** @return list<Workspace> */
    public function listForAccount(int $accountId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT w.id, w.name, w.slug, u.role
             FROM users u
             INNER JOIN workspaces w ON w.id = u.workspace_id
             WHERE u.account_id = :account_id AND u.is_active = 1 AND w.purge_after IS NULL
             ORDER BY w.name, w.id'
        );
        $statement->execute(['account_id' => $accountId]);
        /** @var list<AccountWorkspaceRow> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::workspace(...), $rows);
    }

    /** @return Workspace|null */
    public function findForAccount(int $workspaceId, int $accountId, bool $forUpdate = false): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT w.id, w.name, w.slug, u.role
             FROM workspaces w
             INNER JOIN users u ON u.workspace_id = w.id
             WHERE w.id = :workspace_id AND u.account_id = :account_id AND u.is_active = 1 AND w.purge_after IS NULL
             LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute(['workspace_id' => $workspaceId, 'account_id' => $accountId]);
        /** @var AccountWorkspaceRow|false $workspace */
        $workspace = $statement->fetch(PDO::FETCH_ASSOC);
        return $workspace === false ? null : self::workspace($workspace);
    }

    public function nameById(int $workspaceId): string
    {
        $statement = $this->pdo->prepare('SELECT name FROM workspaces WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $workspaceId]);
        $name = $statement->fetchColumn();
        return is_string($name) ? $name : '';
    }

    public function lockForMemberUpdate(int $workspaceId): void
    {
        $statement = $this->pdo->prepare('SELECT id FROM workspaces WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $workspaceId]);
        $statement->fetchColumn();
    }

    /** @return CreatedWorkspace */
    public function create(string $name, string $slug): array
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO workspaces (name, slug) VALUES (:name, :slug)'
        );
        $statement->execute(['name' => $name, 'slug' => $slug]);
        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'name' => $name,
            'slug' => $slug,
        ];
    }

    public function rename(int $workspaceId, string $name): bool
    {
        $statement = $this->pdo->prepare('UPDATE workspaces SET name = :name WHERE id = :workspace_id AND purge_after IS NULL');
        $statement->execute(['workspace_id' => $workspaceId, 'name' => $name]);
        return $statement->rowCount() === 1;
    }

    /** @return WorkspaceState|null */
    public function stateForUpdate(int $workspaceId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT name, purge_after, purge_after <= UTC_TIMESTAMP() AS purge_due
             FROM workspaces WHERE id = :workspace_id FOR UPDATE'
        );
        $statement->execute(['workspace_id' => $workspaceId]);
        /** @var array{name: mixed, purge_after: mixed, purge_due: mixed}|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return array<int, WorkspaceState|null> */
    public function lockDeletionWorkspaces(int $accountId, int $workspaceId): array
    {
        $ids = [$workspaceId];
        foreach ($this->listForAccount($accountId) as $workspace) {
            if ($workspace['role'] === 'admin' && $workspace['id'] !== $workspaceId) {
                $ids[] = $workspace['id'];
            }
        }

        // Deletions can share a fallback workspace. Acquire their locks in the same order.
        sort($ids, SORT_NUMERIC);
        $states = [];
        foreach ($ids as $id) {
            $states[$id] = $this->stateForUpdate($id);
        }
        return $states;
    }

    /** @return list<DeletedWorkspace> */
    public function deletedForAccount(int $accountId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT w.id, w.name, w.slug, w.purge_after, u.role
             FROM workspaces w
             INNER JOIN users u ON u.workspace_id = w.id
             WHERE u.account_id = :account_id AND u.is_active = 1 AND u.role = 'admin'
               AND w.purge_after > UTC_TIMESTAMP()
             ORDER BY w.purge_after, w.id"
        );
        $statement->execute(['account_id' => $accountId]);
        /** @var list<array{id: mixed, name: mixed, slug: mixed, purge_after: mixed, role: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $row): array => [
            ...self::workspace($row),
            'purge_after' => self::isoTimestamp($row['purge_after']),
        ], $rows);
    }

    public function setPurgeDeadline(int $workspaceId): string
    {
        $statement = $this->pdo->prepare(
            'UPDATE workspaces SET purge_after = UTC_TIMESTAMP() + INTERVAL 7 DAY
             WHERE id = :workspace_id'
        );
        $statement->execute(['workspace_id' => $workspaceId]);
        $workspace = $this->stateForUpdate($workspaceId);
        if ($workspace === null) {
            throw new \RuntimeException('Unable to set a deletion deadline for a missing workspace.');
        }
        /** @var string $purgeAfter */
        $purgeAfter = $workspace['purge_after'];
        return self::isoTimestamp($purgeAfter);
    }

    /** @param list<int> $projectIds */
    public function recordDeletionProjectMoves(int $workspaceId, int $destinationId, array $projectIds): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO workspace_deletion_project_moves (workspace_id, project_id, destination_workspace_id)
             VALUES (:workspace_id, :project_id, :destination_id)'
        );
        foreach ($projectIds as $projectId) {
            $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId, 'destination_id' => $destinationId]);
        }
    }

    /** @return DeletionProjectMove|null */
    public function deletionProjectMoves(int $workspaceId, bool $forUpdate = false): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT destination_workspace_id, project_id FROM workspace_deletion_project_moves
             WHERE workspace_id = :workspace_id ORDER BY project_id' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute(['workspace_id' => $workspaceId]);
        /** @var list<array{destination_workspace_id: mixed, project_id: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) return null;
        return [
            'destination_id' => (int) $rows[0]['destination_workspace_id'],
            'project_ids' => array_map('intval', array_column($rows, 'project_id')),
        ];
    }

    public function clearDeletionProjectMoves(int $workspaceId): void
    {
        $this->pdo->prepare('DELETE FROM workspace_deletion_project_moves WHERE workspace_id = :workspace_id')
            ->execute(['workspace_id' => $workspaceId]);
    }

    /** @return Workspace|null */
    public function findRecoverableForAccount(int $workspaceId, int $accountId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT w.id, w.name, w.slug, u.role
             FROM workspaces w
             INNER JOIN users u ON u.workspace_id = w.id
             WHERE w.id = :workspace_id AND u.account_id = :account_id AND u.is_active = 1
               AND w.purge_after > UTC_TIMESTAMP() FOR UPDATE'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'account_id' => $accountId]);
        /** @var AccountWorkspaceRow|false $workspace */
        $workspace = $statement->fetch(PDO::FETCH_ASSOC);
        return $workspace === false ? null : self::workspace($workspace);
    }

    public function clearPurgeDeadline(int $workspaceId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE workspaces SET purge_after = NULL
             WHERE id = :workspace_id AND purge_after > UTC_TIMESTAMP()'
        );
        $statement->execute(['workspace_id' => $workspaceId]);
        return $statement->rowCount() === 1;
    }

    /** @return list<int> */
    public function expiredIds(): array
    {
        $statement = $this->pdo->prepare('SELECT id FROM workspaces WHERE purge_after <= UTC_TIMESTAMP() ORDER BY id');
        $statement->execute();
        /** @var list<mixed> $ids */
        $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
        return array_map('intval', $ids);
    }

    public function deleteExpired(int $workspaceId): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM workspaces WHERE id = :workspace_id AND purge_after <= UTC_TIMESTAMP()');
        $statement->execute(['workspace_id' => $workspaceId]);
        return $statement->rowCount() === 1;
    }

    private static function isoTimestamp(string $timestamp): string
    {
        return str_replace(' ', 'T', $timestamp) . 'Z';
    }

    /**
     * @param AccountWorkspaceRow $row
     * @return Workspace
     */
    private static function workspace(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'slug' => (string) $row['slug'],
            'role' => (string) $row['role'],
        ];
    }
}
