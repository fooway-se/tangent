<?php

declare(strict_types=1);

namespace Tangent\Modules\Projects;

use PDO;
use Tangent\Modules\Agents\AgentRepository;
use Tangent\Modules\Auth\UserRepository;

final class ProjectTransferSnapshot
{
    private array $tables = [];
    private array $userFields = [];
    private array $agentFields = [];

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $sourceId,
        private readonly int $projectId,
        private readonly int $destinationId,
    ) {
    }

    public function capture(string $table, string $sql, array $userFields = [], array $agentFields = []): void
    {
        $statement = $this->pdo->prepare($sql . ' FOR UPDATE');
        $statement->execute(['workspace_id' => $this->sourceId, 'project_id' => $this->projectId]);
        $this->tables[$table] = $statement->fetchAll(PDO::FETCH_ASSOC);
        $this->userFields[$table] = $userFields;
        $this->agentFields[$table] = $agentFields;
    }

    public function rows(string $table): array
    {
        return $this->tables[$table] ?? [];
    }

    public function replaceRows(string $table, array $rows): void
    {
        $this->tables[$table] = $rows;
    }

    public function remapPrincipals(UserRepository $users, AgentRepository $agents): void
    {
        $directory = $users->projectTransferDirectory($this->sourceId, $this->destinationId);
        $retainedMembers = [];
        $activeAssignments = [];
        // The project repository captures this table before principal remapping.
        // @phpstan-ignore offsetAccess.notFound
        foreach ($this->tables['project_memberships'] as $row) {
            // @phpstan-ignore offsetAccess.notFound
            $membership = $directory[(int) $row['user_id']];
            if (!$membership['source_active'] || !$membership['target_active']
                || $membership['source_role'] !== $membership['target_role']) continue;
            if ($membership['target_role'] !== 'guest') {
                $activeAssignments[(int) $row['user_id']] = (int) $membership['target_id'];
            }
            $retainedMembers[] = [...$row, 'user_id' => (int) $membership['target_id']];
        }
        $this->tables['project_memberships'] = $retainedMembers;
        $agentIds = [];
        foreach ($this->tables as $table => &$rows) {
            foreach ($rows as &$row) {
                // Captured tables and their key maps are populated together by repositories.
                // @phpstan-ignore offsetAccess.notFound
                foreach ($this->userFields[$table] as $field) {
                    if ($row[$field] === null) continue;
                    $sourceUserId = (int) $row[$field];
                    if ($field === 'assignee_id') {
                        $row[$field] = $activeAssignments[$sourceUserId] ?? null;
                        continue;
                    }
                    $directory[$sourceUserId]['target_id'] ??= $users->copyInactiveProjectAuthor(
                        $this->sourceId, $sourceUserId, $this->destinationId,
                    );
                    $row[$field] = (int) $directory[$sourceUserId]['target_id'];
                }
                // Captured tables and their agent key maps are populated together by repositories.
                // @phpstan-ignore offsetAccess.notFound
                foreach ($this->agentFields[$table] as $field => $ownerField) {
                    if ($row[$field] === null) continue;
                    $sourceAgentId = (int) $row[$field];
                    $agentIds[$sourceAgentId] ??= $agents->copyInactiveProjectAuthor(
                        $this->sourceId, $sourceAgentId, $this->destinationId, (int) $row[$ownerField],
                    );
                    $row[$field] = $agentIds[$sourceAgentId];
                }
            }
            unset($row);
        }
        unset($rows);
    }

    public function insertAtDestination(): void
    {
        foreach ($this->tables as $table => $rows) {
            if ($rows === []) continue;
            $columns = array_map(
                static fn (int|string $column): string => '`' . str_replace('`', '``', (string) $column) . '`',
                array_keys($rows[0]),
            );
            $parameters = implode(', ', array_fill(0, count($columns), '?'));
            // Table names come from repository code. Column names come from the captured schema.
            $statement = $this->pdo->prepare("INSERT INTO `{$table}` (" . implode(', ', $columns) . ") VALUES ({$parameters})");
            foreach ($rows as $row) {
                if (array_key_exists('workspace_id', $row)) $row['workspace_id'] = $this->destinationId;
                $statement->execute(array_values($row));
            }
        }
    }
}
