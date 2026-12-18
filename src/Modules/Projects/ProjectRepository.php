<?php

declare(strict_types=1);

namespace Tangent\Modules\Projects;

use PDO;
use PDOException;
use Tangent\Core\ApiException;

final class ProjectRepository
{
    public function hasAnyForUpdate(int $workspaceId): bool
    {
        $statement = $this->pdo->prepare('SELECT id FROM projects WHERE workspace_id = :workspace_id LIMIT 1 FOR UPDATE');
        $statement->execute(['workspace_id' => $workspaceId]);
        return $statement->fetchColumn() !== false;
    }

    public function captureForMove(ProjectTransferSnapshot $snapshot): void
    {
        $snapshot->capture('projects', 'SELECT * FROM projects WHERE workspace_id = :workspace_id AND id = :project_id', ['created_by']);
        $snapshot->capture('project_memberships', 'SELECT * FROM project_memberships WHERE workspace_id = :workspace_id AND project_id = :project_id');
        $snapshot->capture('project_pins', 'SELECT * FROM project_pins WHERE workspace_id = :workspace_id AND project_id = :project_id', ['user_id']);
        $snapshot->capture('milestones', 'SELECT * FROM milestones WHERE workspace_id = :workspace_id AND project_id = :project_id');
        $snapshot->capture('project_notes', 'SELECT * FROM project_notes WHERE workspace_id = :workspace_id AND project_id = :project_id', ['updated_by']);
        $snapshot->capture('project_issue_revisions', 'SELECT * FROM project_issue_revisions WHERE workspace_id = :workspace_id AND project_id = :project_id');
    }

    public function moveInventory(int $workspaceId, bool $forUpdate = false): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, name, purge_after FROM projects WHERE workspace_id = :workspace_id ORDER BY id'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute(['workspace_id' => $workspaceId]);
        $movable = [];
        $pending = 0;
        while ($project = $statement->fetch(PDO::FETCH_ASSOC)) {
            if ($project['purge_after'] !== null) {
                $pending++;
                continue;
            }
            $movable[] = ['id' => (int) $project['id'], 'name' => (string) $project['name']];
        }
        return ['movable' => $movable, 'pending_deletion_count' => $pending];
    }

    public function hasSlug(int $workspaceId, string $slug): bool
    {
        $statement = $this->pdo->prepare('SELECT id FROM projects WHERE workspace_id = :workspace_id AND slug = :slug FOR UPDATE');
        $statement->execute(['workspace_id' => $workspaceId, 'slug' => $slug]);
        return $statement->fetchColumn() !== false;
    }

    public function removeMovedProject(int $workspaceId, int $projectId): void
    {
        $this->pdo->prepare('DELETE FROM projects WHERE workspace_id = :workspace_id AND id = :id')
            ->execute(['workspace_id' => $workspaceId, 'id' => $projectId]);
    }

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function listForWorkspace(int $workspaceId, ?int $membershipUserId = null): array
    {
        $membership = $membershipUserId === null ? '' : ', pm.user_id IS NOT NULL AS is_member, pp.project_id IS NOT NULL AS is_pinned';
        $membershipJoin = $membershipUserId === null
            ? ''
            : ' LEFT JOIN project_memberships pm
                  ON pm.workspace_id = p.workspace_id AND pm.project_id = p.id AND pm.user_id = :membership_user_id
                LEFT JOIN project_pins pp
                  ON pp.workspace_id = p.workspace_id AND pp.project_id = p.id AND pp.user_id = :pin_user_id';
        $statement = $this->pdo->prepare(
            'SELECT p.id, p.workspace_id, p.name, p.slug, p.description, p.status, p.priority, p.archived_from_status,
                    p.github_installation_id, p.github_repository_id, p.github_repository_owner, p.github_repository_name,
                    p.github_repository_full_name, p.github_repository_url, p.github_repository_default_branch,
                    p.created_by, p.created_at, p.updated_at'
            . $membership . '
             FROM projects p' . $membershipJoin . '
             WHERE p.workspace_id = :workspace_id AND p.purge_after IS NULL
             ORDER BY p.name, p.id'
        );
        $parameters = ['workspace_id' => $workspaceId];
        if ($membershipUserId !== null) {
            $parameters['membership_user_id'] = $membershipUserId;
            $parameters['pin_user_id'] = $membershipUserId;
        }
        $statement->execute($parameters);
        return array_map(static function (array $project) use ($membershipUserId): array {
            if ($membershipUserId !== null) {
                $project['is_member'] = (bool) $project['is_member'];
                $project['is_pinned'] = (bool) $project['is_pinned'];
            }
            return self::normalize($project);
        }, $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function find(int $workspaceId, int $projectId, bool $forUpdate = false): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, workspace_id, name, slug, description, status, priority, archived_from_status,
                    github_installation_id, github_repository_id, github_repository_owner, github_repository_name,
                    github_repository_full_name, github_repository_url, github_repository_default_branch,
                    (SELECT project_notes.updated_at
                     FROM project_notes
                     WHERE project_notes.workspace_id = projects.workspace_id
                       AND project_notes.project_id = projects.id
                     LIMIT 1) AS notes_updated_at,
                    created_by, created_at, updated_at
             FROM projects
             WHERE workspace_id = :workspace_id AND id = :id AND purge_after IS NULL
             LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $projectId]);
        $project = $statement->fetch(PDO::FETCH_ASSOC);
        return $project === false ? null : self::normalize($project);
    }

    public function isMember(int $workspaceId, int $projectId, int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM project_memberships
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND user_id = :user_id
             LIMIT 1'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'user_id' => $userId,
        ]);
        return $statement->fetchColumn() !== false;
    }

    public function assignableProjectIdsForMember(int $workspaceId, int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT pm.project_id
             FROM project_memberships pm
             INNER JOIN projects p ON p.workspace_id = pm.workspace_id AND p.id = pm.project_id
             WHERE pm.workspace_id = :workspace_id AND pm.user_id = :user_id AND p.purge_after IS NULL
               AND p.status IN (\'active\', \'paused\')
             ORDER BY p.name, p.id'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'user_id' => $userId]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function assignableProjectIdsForWorkspaceForUpdate(int $workspaceId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT id FROM projects
             WHERE workspace_id = :workspace_id AND purge_after IS NULL AND status IN ('active', 'paused')
             ORDER BY id FOR UPDATE"
        );
        $statement->execute(['workspace_id' => $workspaceId]);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function eligibleProjectIdsForUpdate(int $workspaceId, array $projectIds): array
    {
        $projectIds = array_values(array_unique(array_map('intval', $projectIds)));
        if ($projectIds === []) return [];

        $placeholders = [];
        $parameters = ['workspace_id' => $workspaceId];
        foreach ($projectIds as $index => $projectId) {
            $placeholder = 'project_id_' . $index;
            $placeholders[] = ':' . $placeholder;
            $parameters[$placeholder] = $projectId;
        }
        $statement = $this->pdo->prepare(
            "SELECT id FROM projects
             WHERE workspace_id = :workspace_id AND purge_after IS NULL AND status IN ('active', 'paused')
               AND id IN (" . implode(', ', $placeholders) . ")
             ORDER BY id FOR UPDATE"
        );
        $statement->execute($parameters);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function guestProjectMemberships(int $workspaceId, int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT p.id, p.name, p.status
             FROM project_memberships pm
             INNER JOIN projects p ON p.workspace_id = pm.workspace_id AND p.id = pm.project_id
             WHERE pm.workspace_id = :workspace_id AND pm.user_id = :user_id AND p.purge_after IS NULL
             ORDER BY p.name, p.id'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'user_id' => $userId]);
        return array_map(static fn (array $project): array => [
            'id' => (int) $project['id'],
            'name' => (string) $project['name'],
            'status' => (string) $project['status'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function visibilityForUser(int $workspaceId, int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT p.id, pm.user_id IS NOT NULL AS is_member
             FROM projects p
             LEFT JOIN project_memberships pm
               ON pm.workspace_id = p.workspace_id AND pm.project_id = p.id AND pm.user_id = :user_id
             WHERE p.workspace_id = :workspace_id AND p.purge_after IS NULL
             ORDER BY p.id'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'user_id' => $userId]);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'is_member' => (bool) $row['is_member'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function create(
        int $workspaceId,
        string $name,
        string $slug,
        string $description,
        int $creatorId,
        ?array $githubRepository = null,
    ): array
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO projects
                    (workspace_id, name, slug, description, status, github_installation_id, github_repository_id,
                     github_repository_owner, github_repository_name, github_repository_full_name, github_repository_url,
                     github_repository_default_branch, created_by)
                 VALUES
                    (:workspace_id, :name, :slug, :description, :status, :github_installation_id, :github_repository_id,
                     :github_repository_owner, :github_repository_name, :github_repository_full_name, :github_repository_url,
                     :github_repository_default_branch, :created_by)'
            );
            $statement->execute([
                'workspace_id' => $workspaceId,
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'status' => 'active',
                'github_installation_id' => $githubRepository['installation_id'] ?? null,
                'github_repository_id' => $githubRepository['id'] ?? null,
                'github_repository_owner' => $githubRepository['owner'] ?? null,
                'github_repository_name' => $githubRepository['name'] ?? null,
                'github_repository_full_name' => $githubRepository['full_name'] ?? null,
                'github_repository_url' => $githubRepository['html_url'] ?? null,
                'github_repository_default_branch' => $githubRepository['default_branch'] ?? null,
                'created_by' => $creatorId,
            ]);
            $projectId = (int) $this->pdo->lastInsertId();
            $this->addMember($workspaceId, $projectId, $creatorId);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (PDOException $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                throw new ApiException(409, 'project_slug_taken', 'A project with this name already exists.');
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return $this->find($workspaceId, $projectId) ?? [];
    }

    public function listDeleted(int $workspaceId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT id, name, DATE_FORMAT(purge_after, '%Y-%m-%dT%H:%i:%sZ') AS purge_after
             FROM projects WHERE workspace_id = :workspace_id AND purge_after > UTC_TIMESTAMP()
             ORDER BY purge_after, id"
        );
        $statement->execute(['workspace_id' => $workspaceId]);
        return array_map(static fn (array $project): array => [
            ...$project, 'id' => (int) $project['id'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function scheduleDeletion(int $workspaceId, int $projectId): string
    {
        $this->pdo->prepare(
            'UPDATE projects SET purge_after = UTC_TIMESTAMP() + INTERVAL 7 DAY, updated_at = updated_at
             WHERE workspace_id = :workspace_id AND id = :id AND purge_after IS NULL'
        )->execute(['workspace_id' => $workspaceId, 'id' => $projectId]);
        $statement = $this->pdo->prepare(
            "SELECT DATE_FORMAT(purge_after, '%Y-%m-%dT%H:%i:%sZ')
             FROM projects WHERE workspace_id = :workspace_id AND id = :id"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $projectId]);
        return (string) $statement->fetchColumn();
    }

    public function restoreDeleted(int $workspaceId, int $projectId): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE projects SET purge_after = NULL, updated_at = updated_at
             WHERE workspace_id = :workspace_id AND id = :id AND purge_after > UTC_TIMESTAMP()'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $projectId]);
        return $statement->rowCount() === 1;
    }

    public function expiredDeletions(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT workspace_id, id FROM projects WHERE purge_after <= UTC_TIMESTAMP() ORDER BY purge_after, id'
        );
        $statement->execute();
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function lockExpiredDeletion(int $workspaceId, int $projectId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT id FROM projects WHERE workspace_id = :workspace_id AND id = :id
             AND purge_after <= UTC_TIMESTAMP() FOR UPDATE'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $projectId]);
        return $statement->fetchColumn() !== false;
    }

    public function purgeDeleted(int $workspaceId, int $projectId): void
    {
        $this->pdo->prepare(
            'DELETE FROM projects WHERE workspace_id = :workspace_id AND id = :id AND purge_after <= UTC_TIMESTAMP()'
        )->execute(['workspace_id' => $workspaceId, 'id' => $projectId]);
    }

    public function update(int $workspaceId, int $projectId, array $project): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE projects
             SET name = :name, description = :description, status = :status, priority = :priority,
                 archived_from_status = :archived_from_status,
                 github_installation_id = :github_installation_id, github_repository_id = :github_repository_id,
                 github_repository_owner = :github_repository_owner, github_repository_name = :github_repository_name,
                 github_repository_full_name = :github_repository_full_name, github_repository_url = :github_repository_url,
                 github_repository_default_branch = :github_repository_default_branch
             WHERE workspace_id = :workspace_id AND id = :id'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'id' => $projectId,
            'name' => $project['name'],
            'description' => $project['description'],
            'status' => $project['status'],
            'priority' => $project['priority'],
            'archived_from_status' => $project['archived_from_status'],
            'github_installation_id' => $project['github_repository']['installation_id'] ?? null,
            'github_repository_id' => $project['github_repository']['id'] ?? null,
            'github_repository_owner' => $project['github_repository']['owner'] ?? null,
            'github_repository_name' => $project['github_repository']['name'] ?? null,
            'github_repository_full_name' => $project['github_repository']['full_name'] ?? null,
            'github_repository_url' => $project['github_repository']['html_url'] ?? null,
            'github_repository_default_branch' => $project['github_repository']['default_branch'] ?? null,
        ]);

        if ($statement->rowCount() > 0) return true;

        $exists = $this->pdo->prepare(
            'SELECT 1 FROM projects WHERE workspace_id = :workspace_id AND id = :id LIMIT 1 FOR UPDATE'
        );
        $exists->execute(['workspace_id' => $workspaceId, 'id' => $projectId]);
        return $exists->fetchColumn() !== false;
    }

    public function notes(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT content, updated_at
             FROM project_notes
             WHERE workspace_id = :workspace_id AND project_id = :project_id
             LIMIT 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        $notes = $statement->fetch(PDO::FETCH_ASSOC);
        return $notes === false ? ['notes' => '', 'updated_at' => null] : [
            'notes' => $notes['content'],
            'updated_at' => $notes['updated_at'],
        ];
    }

    public function saveNotes(int $workspaceId, int $projectId, int $userId, string $content): array
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO project_notes (workspace_id, project_id, content, updated_by)
             VALUES (:workspace_id, :project_id, :content, :updated_by)
             ON DUPLICATE KEY UPDATE content = VALUES(content), updated_by = VALUES(updated_by),
                updated_at = CURRENT_TIMESTAMP'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'content' => $content,
            'updated_by' => $userId,
        ]);
        return $this->notes($workspaceId, $projectId);
    }

    public function members(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.workspace_id, u.name, u.email, u.role, u.is_active, pm.created_at AS joined_at
             FROM project_memberships pm
             INNER JOIN users u ON u.workspace_id = pm.workspace_id AND u.id = pm.user_id
             WHERE pm.workspace_id = :workspace_id AND pm.project_id = :project_id
             ORDER BY u.name, u.id'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        return array_map(static function (array $member): array {
            $member['id'] = (int) $member['id'];
            $member['workspace_id'] = (int) $member['workspace_id'];
            return $member;
        }, $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function addMember(int $workspaceId, int $projectId, int $userId): void
    {
        $statement = $this->pdo->prepare(
            'INSERT IGNORE INTO project_memberships (workspace_id, project_id, user_id)
             VALUES (:workspace_id, :project_id, :user_id)'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'user_id' => $userId,
        ]);
    }

    public function removeMember(int $workspaceId, int $projectId, int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM project_memberships
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND user_id = :user_id'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'user_id' => $userId,
        ]);
        return $statement->rowCount() > 0;
    }

    public function pin(int $workspaceId, int $projectId, int $userId): void
    {
        $statement = $this->pdo->prepare(
            'INSERT IGNORE INTO project_pins (workspace_id, user_id, project_id)
             VALUES (:workspace_id, :user_id, :project_id)'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'user_id' => $userId,
            'project_id' => $projectId,
        ]);
    }

    public function unpin(int $workspaceId, int $projectId, int $userId): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM project_pins
             WHERE workspace_id = :workspace_id AND user_id = :user_id AND project_id = :project_id'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'user_id' => $userId,
            'project_id' => $projectId,
        ]);
    }

    private static function normalize(array $project): array
    {
        foreach (['id', 'workspace_id', 'created_by'] as $field) {
            $project[$field] = (int) $project[$field];
        }
        if (array_key_exists('is_pinned', $project)) $project['is_pinned'] = (bool) $project['is_pinned'];
        if ($project['github_repository_id'] === null) {
            $project['github_repository'] = null;
        } else {
            $project['github_repository'] = [
                'id' => (int) $project['github_repository_id'],
                'installation_id' => (int) $project['github_installation_id'],
                'owner' => $project['github_repository_owner'],
                'name' => $project['github_repository_name'],
                'full_name' => $project['github_repository_full_name'],
                'html_url' => $project['github_repository_url'],
                'default_branch' => $project['github_repository_default_branch'],
            ];
        }
        unset(
            $project['github_installation_id'],
            $project['github_repository_id'],
            $project['github_repository_owner'],
            $project['github_repository_name'],
            $project['github_repository_full_name'],
            $project['github_repository_url'],
            $project['github_repository_default_branch'],
        );
        return $project;
    }
}
