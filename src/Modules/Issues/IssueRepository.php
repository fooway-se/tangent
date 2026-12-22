<?php

declare(strict_types=1);

namespace Tangent\Modules\Issues;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Tangent\Modules\Projects\ProjectTransferSnapshot;

/**
 * @phpstan-type IssueRow array{
 *   id: mixed, workspace_id: mixed, project_id: mixed, title: mixed, description: mixed,
 *   context: mixed, expected_outcome: mixed, acceptance_criteria: mixed, type: mixed,
 *   assignee_id: mixed, status: mixed, priority: mixed, due_date: mixed, created_by: mixed,
 *   source_channel_id: mixed, source_message_id: mixed, is_shared: mixed, is_ongoing?: mixed,
 *   is_blocked?: mixed, blocked_at?: mixed, blocking_reason?: mixed, milestone_id: mixed,
 *   sort_order: mixed, approval_requested_at: mixed, approved_by: mixed, approved_at: mixed,
 *   created_at: mixed, updated_at: mixed, deleted_at: mixed, discussion_count?: mixed
 * }
 * @phpstan-type Issue array{
 *   id: int, workspace_id: int, project_id: int, title: string, description: string,
 *   context: string, expected_outcome: string, acceptance_criteria: string, type: string,
 *   assignee_id: int|null, status: string, priority: string, due_date: string|null, created_by: int,
 *   source_channel_id: int|null, source_message_id: int|null, is_shared: bool, is_ongoing: bool,
 *   is_blocked: bool, blocked_at: string|null, blocking_reason: string|null, milestone_id: int|null,
 *   sort_order: int, approval_requested_at: string|null, approved_by: int|null, approved_at: string|null,
 *   created_at: string, updated_at: string, deleted_at: string|null, discussion_count: int
 * }
 * @phpstan-type IssueUpdate array{
 *   title: string, description: string, context: string, expected_outcome: string, acceptance_criteria: string,
 *   type: string, assignee_id: int|null, status: string, priority: string, due_date: string|null,
 *   is_shared: bool, is_ongoing: bool, is_blocked: bool, blocked_at: string|null, blocking_reason: string|null,
 *   milestone_id: int|null, sort_order: int, approval_requested_at: string|null, approved_by: int|null, approved_at: string|null
 * }
 * @phpstan-type AgentIssueRow array{
 *   id: mixed, workspace_id: mixed, project_id: mixed, title: mixed, description: mixed,
 *   context: mixed, expected_outcome: mixed, acceptance_criteria: mixed, type: mixed,
 *   status: mixed, priority: mixed, due_date: mixed, is_ongoing: mixed, milestone_id: mixed,
 *   milestone_name: mixed, created_at: mixed, updated_at: mixed
 * }
 * @phpstan-type AgentIssue array{
 *   id: int, workspace_id: int, project_id: int, title: string, description: string,
 *   context: string, expected_outcome: string, acceptance_criteria: string, type: string,
 *   status: string, priority: string, due_date: string|null, is_ongoing: bool,
 *   milestone_id: int|null, milestone_name: string|null, created_at: string, updated_at: string
 * }
 */
final class IssueRepository
{
    public function deleteForProject(int $workspaceId, int $projectId): void
    {
        $this->pdo->prepare('DELETE FROM issues WHERE workspace_id = :workspace_id AND project_id = :project_id')
            ->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
    }

    public function captureForMove(ProjectTransferSnapshot $snapshot): void
    {
        $snapshot->capture('issues', 'SELECT * FROM issues WHERE workspace_id = :workspace_id AND project_id = :project_id',
            ['created_by', 'assignee_id', 'approved_by'],
        );
        $snapshot->capture('issue_status_history',
            'SELECT h.* FROM issue_status_history h INNER JOIN issues i ON i.workspace_id = h.workspace_id AND i.id = h.issue_id
             WHERE i.workspace_id = :workspace_id AND i.project_id = :project_id',
            ['actor_id'], ['agent_id' => 'actor_id'],
        );
    }

    public function hasCrossProjectLinks(int $workspaceId, int $projectId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT i.id FROM issues i
             LEFT JOIN channels c ON c.workspace_id = i.workspace_id AND c.id = i.source_channel_id
             LEFT JOIN milestones m ON m.workspace_id = i.workspace_id AND m.id = i.milestone_id
             WHERE i.workspace_id = :workspace_id AND (
                 (i.project_id = :outgoing_id AND (
                     (i.source_channel_id IS NOT NULL AND NOT (c.project_id <=> i.project_id))
                     OR (i.milestone_id IS NOT NULL AND NOT (m.project_id <=> i.project_id))
                 )) OR (i.project_id <> :incoming_id AND (c.project_id = :channel_project OR m.project_id = :milestone_project))
             ) LIMIT 1 FOR UPDATE'
        );
        $statement->execute([
            'workspace_id' => $workspaceId, 'outgoing_id' => $projectId, 'incoming_id' => $projectId,
            'channel_project' => $projectId, 'milestone_project' => $projectId,
        ]);
        return $statement->fetchColumn() !== false;
    }

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array{id: int, project_id: int, project_name: string, title: string, blocked_at: string, blocking_reason: string|null}>
     */
    public function blockedForNotifications(int $workspaceId, string $cutoff): array
    {
        $statement = $this->pdo->prepare(
            "SELECT issues.id, issues.project_id, issues.title, issues.blocked_at, issues.blocking_reason,
                    projects.name AS project_name
             FROM issues
             INNER JOIN projects ON projects.workspace_id = issues.workspace_id AND projects.id = issues.project_id
                                 AND projects.purge_after IS NULL
             WHERE issues.workspace_id = :workspace_id AND projects.workspace_id = :project_workspace_id
               AND projects.status <> 'archived' AND issues.is_blocked = 1
               AND issues.blocked_at IS NOT NULL AND issues.blocked_at <= :cutoff
               AND issues.status NOT IN ('done', 'cancelled') AND issues.deleted_at IS NULL
             ORDER BY projects.name, issues.blocked_at, issues.id"
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_workspace_id' => $workspaceId,
            'cutoff' => $cutoff,
        ]);
        /** @var list<array{id: mixed, project_id: mixed, project_name: mixed, title: mixed, blocked_at: mixed, blocking_reason: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'project_id' => (int) $row['project_id'],
            'project_name' => (string) $row['project_name'],
            'title' => (string) $row['title'],
            'blocked_at' => (string) $row['blocked_at'],
            'blocking_reason' => $row['blocking_reason'] === null ? null : (string) $row['blocking_reason'],
        ], $rows);
    }

    /** @return list<Issue> */
    public function listForProject(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT id, workspace_id, project_id, title, description, context, expected_outcome, acceptance_criteria,
                    issue_type AS type, assignee_id, status, priority, due_date, created_by,
                    source_channel_id, source_message_id, is_shared, is_ongoing, is_blocked, blocked_at, blocking_reason, milestone_id, sort_order, approval_requested_at, approved_by, approved_at,
                    created_at, updated_at, deleted_at,
                    (SELECT COUNT(*) FROM issue_discussion_messages discussion
                     WHERE discussion.workspace_id = issues.workspace_id AND discussion.issue_id = issues.id) AS discussion_count
             FROM issues
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND deleted_at IS NULL
             ORDER BY FIELD(status, 'backlog', 'todo', 'doing', 'testing', 'done', 'cancelled'), id DESC"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        /** @var list<IssueRow> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::normalize(...), $rows);
    }

    /** @return list<AgentIssue> */
    public function listForAgent(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT issues.id, issues.workspace_id, issues.project_id, issues.title, issues.description,
                    issues.context, issues.expected_outcome, issues.acceptance_criteria,
                    issues.issue_type AS type, issues.status, issues.priority, issues.due_date,
                    issues.is_ongoing, issues.milestone_id, milestones.name AS milestone_name,
                    issues.created_at, issues.updated_at
             FROM issues
             LEFT JOIN milestones ON milestones.workspace_id = issues.workspace_id AND milestones.id = issues.milestone_id
             WHERE issues.workspace_id = :workspace_id AND issues.project_id = :project_id
               AND issues.deleted_at IS NULL AND issues.status IN ('backlog', 'todo', 'doing', 'testing')
             ORDER BY FIELD(issues.status, 'doing', 'testing', 'todo', 'backlog'), issues.updated_at DESC, issues.id DESC"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        /** @var list<AgentIssueRow> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::normalizeAgent(...), $rows);
    }

    /** @return AgentIssue|null */
    public function findForAgent(int $workspaceId, int $issueId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT issues.id, issues.workspace_id, issues.project_id, issues.title, issues.description,
                    issues.context, issues.expected_outcome, issues.acceptance_criteria,
                    issues.issue_type AS type, issues.status, issues.priority, issues.due_date,
                    issues.is_ongoing, issues.milestone_id, milestones.name AS milestone_name,
                    issues.created_at, issues.updated_at
             FROM issues
             LEFT JOIN milestones ON milestones.workspace_id = issues.workspace_id AND milestones.id = issues.milestone_id
             WHERE issues.workspace_id = :workspace_id AND issues.id = :id AND issues.deleted_at IS NULL
             LIMIT 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $issueId]);
        /** @var AgentIssueRow|false $issue */
        $issue = $statement->fetch(PDO::FETCH_ASSOC);
        return $issue === false ? null : self::normalizeAgent($issue);
    }

    public function setAgentStatus(int $workspaceId, int $issueId, string $status): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE issues SET status = :status
             WHERE workspace_id = :workspace_id AND id = :id AND deleted_at IS NULL'
        );
        $statement->execute(['status' => $status, 'workspace_id' => $workspaceId, 'id' => $issueId]);
        $changed = $statement->rowCount() > 0;
        if ($changed) {
            $projectId = $this->projectIdForIssue($workspaceId, $issueId);
            if ($projectId !== null) $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
        }
        return $changed;
    }

    /**
     * @param array<array-key, int> $projectIds
     * @return list<Issue>
     */
    public function listOpenAssignedToUser(int $workspaceId, int $userId, array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $projectPlaceholders = [];
        $parameters = ['workspace_id' => $workspaceId, 'assignee_id' => $userId];
        foreach (array_values($projectIds) as $index => $projectId) {
            $placeholder = 'project_' . $index;
            $projectPlaceholders[] = ':' . $placeholder;
            $parameters[$placeholder] = $projectId;
        }

        $statement = $this->pdo->prepare(
            "SELECT issues.id, issues.workspace_id, issues.project_id, title, description, context, expected_outcome, acceptance_criteria,
                    issue_type AS type, assignee_id, status, priority, issues.due_date, created_by,
                    source_channel_id, source_message_id, is_shared, issues.is_ongoing, issues.milestone_id, milestones.name AS milestone_name,
                    milestones.due_date AS milestone_due_date, sort_order, approval_requested_at, approved_by, approved_at,
                    issues.created_at, issues.updated_at, issues.deleted_at,
                    (SELECT COUNT(*) FROM issue_discussion_messages discussion
                     WHERE discussion.workspace_id = issues.workspace_id AND discussion.issue_id = issues.id) AS discussion_count
             FROM issues
             LEFT JOIN milestones ON milestones.workspace_id = issues.workspace_id AND milestones.id = issues.milestone_id
             WHERE issues.workspace_id = :workspace_id AND issues.assignee_id = :assignee_id AND issues.deleted_at IS NULL
               AND issues.status IN ('backlog', 'todo', 'doing', 'testing')
               AND issues.project_id IN (" . implode(', ', $projectPlaceholders) . ")
             ORDER BY issues.updated_at DESC, issues.id DESC"
        );
        $statement->execute($parameters);
        /** @var list<IssueRow> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::normalize(...), $rows);
    }

    public function projectListRevision(int $workspaceId, int $projectId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT active_revision FROM project_issue_revisions
             WHERE workspace_id = :workspace_id AND project_id = :project_id LIMIT 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        $revision = $statement->fetchColumn();
        return $revision === false ? 0 : (int) $revision;
    }

    /** @param array<array-key, int> $projectIds */
    public function taskCollectionRevision(int $workspaceId, array $projectIds): int
    {
        if ($projectIds === []) return 0;
        [$filter, $parameters] = self::idFilter($projectIds, 'task_project');
        $statement = $this->pdo->prepare(
            'SELECT COALESCE(SUM(task_revision), 0) FROM project_issue_revisions
             WHERE workspace_id = :workspace_id AND project_id IN (' . $filter . ')'
        );
        $statement->execute(['workspace_id' => $workspaceId, ...$parameters]);
        return (int) $statement->fetchColumn();
    }

    /** @return Issue */
    public function create(
        int $workspaceId,
        int $projectId,
        string $title,
        string $description,
        int $creatorId,
        ?int $sourceChannelId = null,
        ?int $sourceMessageId = null,
        string $type = 'task',
        ?int $assigneeId = null,
        ?int $milestoneId = null,
        bool $isShared = false,
        bool $isOngoing = false,
        bool $approvalRequested = false,
        string $priority = 'medium',
        ?string $dueDate = null,
        string $context = '',
        string $expectedOutcome = '',
        string $acceptanceCriteria = '',
    ): array {
        $statement = $this->pdo->prepare(
            "INSERT INTO issues (
                workspace_id, project_id, title, description, context, expected_outcome, acceptance_criteria,
                issue_type, status, priority, due_date, created_by, assignee_id,
                source_channel_id, source_message_id, is_shared, is_ongoing, milestone_id, approval_requested_at
             ) VALUES (
                :workspace_id, :project_id, :title, :description, :context, :expected_outcome, :acceptance_criteria,
                :type, 'backlog', :priority, :due_date, :created_by, :assignee_id,
                :source_channel_id, :source_message_id, :is_shared, :is_ongoing, :milestone_id, :approval_requested_at
             )"
        );
        $approvalRequestedAt = $approvalRequested ? gmdate('Y-m-d H:i:s') : null;
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'title' => $title,
            'description' => $description,
            'context' => $context,
            'expected_outcome' => $expectedOutcome,
            'acceptance_criteria' => $acceptanceCriteria,
            'type' => $type,
            'priority' => $priority,
            'due_date' => $dueDate,
            'created_by' => $creatorId,
            'assignee_id' => $assigneeId,
            'source_channel_id' => $sourceChannelId,
            'source_message_id' => $sourceMessageId,
            'is_shared' => $isShared ? 1 : 0,
            'is_ongoing' => $isOngoing ? 1 : 0,
            'milestone_id' => $milestoneId,
            'approval_requested_at' => $approvalRequestedAt,
        ]);

        $issueId = (int) $this->pdo->lastInsertId();
        $sortOrder = $this->maxSortOrder($workspaceId, $projectId, $milestoneId) + 1;
        $rank = $this->pdo->prepare(
            'UPDATE issues SET sort_order = :sort_order WHERE workspace_id = :workspace_id AND id = :id'
        );
        $rank->execute(['workspace_id' => $workspaceId, 'id' => $issueId, 'sort_order' => $sortOrder]);
        $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
        // Keep the existing fallback in case the inserted row cannot be selected again.
        // @phpstan-ignore return.type
        return $this->find($workspaceId, $issueId) ?? [];
    }

    /** @return Issue|null */
    public function find(int $workspaceId, int $issueId, bool $forUpdate = false): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, workspace_id, project_id, title, description, context, expected_outcome, acceptance_criteria,
                    issue_type AS type, assignee_id, status, priority, due_date, created_by,
                    source_channel_id, source_message_id, is_shared, is_ongoing, is_blocked, blocked_at, blocking_reason, milestone_id, sort_order, approval_requested_at, approved_by, approved_at,
                    created_at, updated_at, deleted_at,
                    (SELECT COUNT(*) FROM issue_discussion_messages discussion
                     WHERE discussion.workspace_id = issues.workspace_id AND discussion.issue_id = issues.id) AS discussion_count
             FROM issues WHERE workspace_id = :workspace_id AND id = :id AND deleted_at IS NULL LIMIT 1'
                . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $issueId]);
        /** @var IssueRow|false $issue */
        $issue = $statement->fetch(PDO::FETCH_ASSOC);
        return $issue === false ? null : self::normalize($issue);
    }

    /**
     * @param array<array-key, int> $issueIds
     * @return list<array{id: int, title: string, assignee_id: int|null, is_shared: bool, is_ongoing: bool, milestone_id: int|null}>
     */
    public function findManyForProjectForUpdate(int $workspaceId, int $projectId, array $issueIds): array
    {
        if ($issueIds === []) return [];
        [$idFilter, $idParameters] = self::idFilter($issueIds, 'issue_id');
        $statement = $this->pdo->prepare(
            'SELECT id, title, assignee_id, is_shared, is_ongoing, milestone_id
             FROM issues
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND deleted_at IS NULL
               AND id IN (' . $idFilter . ')
             ORDER BY id FOR UPDATE'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            ...$idParameters,
        ]);
        /** @var list<array{id: mixed, title: mixed, assignee_id: mixed, is_shared: mixed, is_ongoing: mixed, milestone_id: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $byId = [];
        foreach ($rows as $issue) {
            $normalized = [
                'id' => (int) $issue['id'],
                'title' => (string) $issue['title'],
                'assignee_id' => $issue['assignee_id'] === null ? null : (int) $issue['assignee_id'],
                'is_shared' => (bool) $issue['is_shared'],
                'is_ongoing' => (bool) $issue['is_ongoing'],
                'milestone_id' => $issue['milestone_id'] === null ? null : (int) $issue['milestone_id'],
            ];
            $byId[$normalized['id']] = $normalized;
        }

        $ordered = [];
        foreach ($issueIds as $issueId) {
            if (isset($byId[$issueId])) $ordered[] = $byId[$issueId];
        }
        return $ordered;
    }

    /** @param Issue $issue */
    /** @param IssueUpdate $issue */
    public function update(int $workspaceId, int $issueId, array $issue): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE issues
             SET title = :title, description = :description, context = :context, expected_outcome = :expected_outcome,
                 acceptance_criteria = :acceptance_criteria, issue_type = :type, assignee_id = :assignee_id,
                 status = :status, priority = :priority, due_date = :due_date,
                 is_shared = :is_shared, is_ongoing = :is_ongoing, is_blocked = :is_blocked,
                 blocked_at = :blocked_at, blocking_reason = :blocking_reason,
                 milestone_id = :milestone_id, sort_order = :sort_order,
                 approval_requested_at = :approval_requested_at, approved_by = :approved_by, approved_at = :approved_at
             WHERE workspace_id = :workspace_id AND id = :id AND deleted_at IS NULL'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'id' => $issueId,
            'title' => $issue['title'],
            'description' => $issue['description'],
            'context' => $issue['context'],
            'expected_outcome' => $issue['expected_outcome'],
            'acceptance_criteria' => $issue['acceptance_criteria'],
            'type' => $issue['type'],
            'assignee_id' => $issue['assignee_id'],
            'status' => $issue['status'],
            'priority' => $issue['priority'],
            'due_date' => $issue['due_date'],
            'is_shared' => $issue['is_shared'] ? 1 : 0,
            'is_ongoing' => $issue['is_ongoing'] ? 1 : 0,
            'is_blocked' => $issue['is_blocked'] ? 1 : 0,
            'blocked_at' => $issue['blocked_at'],
            'blocking_reason' => $issue['blocking_reason'],
            'milestone_id' => $issue['milestone_id'],
            'sort_order' => $issue['sort_order'],
            'approval_requested_at' => $issue['approval_requested_at'],
            'approved_by' => $issue['approved_by'],
            'approved_at' => $issue['approved_at'],
        ]);

        if ($statement->rowCount() > 0) {
            $projectId = $this->projectIdForIssue($workspaceId, $issueId);
            if ($projectId !== null) $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
            return true;
        }

        $exists = $this->pdo->prepare(
            'SELECT 1 FROM issues
             WHERE workspace_id = :workspace_id AND id = :id AND deleted_at IS NULL
             LIMIT 1 FOR UPDATE'
        );
        $exists->execute(['workspace_id' => $workspaceId, 'id' => $issueId]);
        return $exists->fetchColumn() !== false;
    }

    /** @param array<array-key, int> $issueIds */
    public function bulkSetShared(int $workspaceId, int $projectId, array $issueIds, bool $isShared): int
    {
        if ($issueIds === []) return 0;
        [$idFilter, $idParameters] = self::idFilter($issueIds, 'issue_id');
        $statement = $this->pdo->prepare(
            'UPDATE issues SET is_shared = :is_shared
             WHERE workspace_id = :workspace_id AND project_id = :project_id
               AND deleted_at IS NULL AND is_shared <> :current_is_shared
               AND id IN (' . $idFilter . ')'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'is_shared' => $isShared ? 1 : 0,
            'current_is_shared' => $isShared ? 1 : 0,
            ...$idParameters,
        ]);
        if ($statement->rowCount() > 0) $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
        return $statement->rowCount();
    }

    /** @param array<array-key, int> $issueIds */
    public function bulkAssignToMember(int $workspaceId, int $projectId, array $issueIds, ?int $assigneeId): int
    {
        if ($issueIds === []) return 0;
        [$idFilter, $idParameters] = self::idFilter($issueIds, 'issue_id');
        $statement = $this->pdo->prepare(
            'UPDATE issues SET assignee_id = :assignee_id
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND deleted_at IS NULL
               AND NOT (assignee_id <=> :current_assignee_id)
               AND id IN (' . $idFilter . ')'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'assignee_id' => $assigneeId,
            'current_assignee_id' => $assigneeId,
            ...$idParameters,
        ]);
        if ($statement->rowCount() > 0) $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
        return $statement->rowCount();
    }

    /** @param array<array-key, int> $issueIds */
    public function moveUnassignedToMilestoneBatch(
        int $workspaceId,
        int $projectId,
        array $issueIds,
        int $milestoneId,
        int $firstSortOrder,
    ): int {
        if ($issueIds === []) return 0;
        [$idFilter, $idParameters] = self::idFilter($issueIds, 'issue_id');
        $sortOrderCases = [];
        $caseParameters = [];
        foreach (array_values($issueIds) as $index => $issueId) {
            $issueParameter = 'sort_issue_' . $index;
            $sortParameter = 'sort_order_' . $index;
            $sortOrderCases[] = 'WHEN :' . $issueParameter . ' THEN :' . $sortParameter;
            $caseParameters[$issueParameter] = $issueId;
            $caseParameters[$sortParameter] = $firstSortOrder + $index;
        }
        $statement = $this->pdo->prepare(
            'UPDATE issues SET milestone_id = :milestone_id,
                 sort_order = CASE id ' . implode(' ', $sortOrderCases) . ' ELSE sort_order END
             WHERE workspace_id = :workspace_id AND project_id = :project_id
               AND milestone_id IS NULL AND is_ongoing = 0 AND deleted_at IS NULL
               AND id IN (' . $idFilter . ')'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'milestone_id' => $milestoneId,
            ...$idParameters,
            ...$caseParameters,
        ]);
        if ($statement->rowCount() > 0) $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
        return $statement->rowCount();
    }

    public function maxSortOrder(int $workspaceId, int $projectId, ?int $milestoneId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COALESCE(MAX(sort_order), 0) FROM issues
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND milestone_id <=> :milestone_id'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'milestone_id' => $milestoneId,
        ]);
        return (int) $statement->fetchColumn();
    }

    public function moveWithinMilestone(
        int $workspaceId,
        int $projectId,
        ?int $milestoneId,
        int $issueId,
        string $direction,
        bool $isOngoing,
    ): void
    {
        // IssuesService locks the project row to serialize reorders without locking every issue row.
        $statement = $this->pdo->prepare(
            "SELECT id, sort_order FROM issues
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND milestone_id <=> :milestone_id
               AND is_ongoing = :is_ongoing
               AND status IN ('backlog', 'todo', 'doing', 'testing') AND deleted_at IS NULL
             ORDER BY sort_order, id"
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'milestone_id' => $milestoneId,
            'is_ongoing' => $isOngoing ? 1 : 0,
        ]);
        /** @var list<array{id: mixed, sort_order: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $index = array_search($issueId, array_map(static fn (array $row): int => (int) $row['id'], $rows), true);
        if (!is_int($index)) return;
        $neighborIndex = $index + ($direction === 'up' ? -1 : 1);
        if (!isset($rows[$neighborIndex])) return;

        // array_search above returned this index from the same list.
        // @phpstan-ignore offsetAccess.notFound
        $current = $rows[$index];
        $neighbor = $rows[$neighborIndex];
        $update = $this->pdo->prepare(
            'UPDATE issues SET sort_order = :sort_order WHERE workspace_id = :workspace_id AND id = :id'
        );
        $update->execute([
            'workspace_id' => $workspaceId,
            'id' => (int) $current['id'],
            'sort_order' => (int) $neighbor['sort_order'],
        ]);
        $update->execute([
            'workspace_id' => $workspaceId,
            'id' => (int) $neighbor['id'],
            'sort_order' => (int) $current['sort_order'],
        ]);
        $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
    }

    public function recordStatusTransition(
        int $workspaceId,
        int $issueId,
        ?int $actorId,
        string $from,
        string $to,
        ?int $agentId = null,
    ): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO issue_status_history (workspace_id, issue_id, actor_id, agent_id, from_status, to_status)
             VALUES (:workspace_id, :issue_id, :actor_id, :agent_id, :from_status, :to_status)'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'issue_id' => $issueId,
            'actor_id' => $actorId,
            'agent_id' => $agentId,
            'from_status' => $from,
            'to_status' => $to,
        ]);
    }

    /**
     * @return list<array{id: int, from_status: string|null, to_status: string, actor_name: string, created_at: string}>
     */
    public function statusHistory(int $workspaceId, int $issueId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT h.id, h.from_status, h.to_status, COALESCE(a.name, u.name, 'System') AS actor_name, h.created_at
             FROM issue_status_history h
             LEFT JOIN users u ON u.workspace_id = h.workspace_id AND u.id = h.actor_id
             LEFT JOIN agent_identities a ON a.workspace_id = h.workspace_id AND a.id = h.agent_id
             WHERE h.workspace_id = :workspace_id AND h.issue_id = :issue_id
             ORDER BY h.id DESC LIMIT 20"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'issue_id' => $issueId]);
        /** @var list<array{id: mixed, from_status: mixed, to_status: mixed, actor_name: mixed, created_at: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'from_status' => $row['from_status'] === null ? null : (string) $row['from_status'],
            'to_status' => (string) $row['to_status'],
            'actor_name' => (string) $row['actor_name'],
            'created_at' => (string) $row['created_at'],
        ], $rows);
    }

    /**
     * @return array{total: int, open: int, done: int, blocked: int, overdue: int}
     */
    public function projectStatistics(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(status IN ('backlog', 'todo', 'doing', 'testing')) AS open,
                    SUM(status = 'done') AS done,
                    SUM(is_blocked = 1 AND status IN ('backlog', 'todo', 'doing', 'testing')) AS blocked,
                    SUM(due_date IS NOT NULL AND due_date < CURRENT_DATE
                        AND status IN ('backlog', 'todo', 'doing', 'testing')) AS overdue
             FROM issues
             WHERE workspace_id = :workspace_id AND project_id = :project_id
               AND deleted_at IS NULL AND status <> 'cancelled'"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        $summary = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'total' => (int) ($summary['total'] ?? 0),
            'open' => (int) ($summary['open'] ?? 0),
            'done' => (int) ($summary['done'] ?? 0),
            'blocked' => (int) ($summary['blocked'] ?? 0),
            'overdue' => (int) ($summary['overdue'] ?? 0),
        ];
    }

    /**
     * @return list<array{assignee_id: int|null, assignee_name: string, backlog: int, todo: int, doing: int, testing: int, total: int, blocked: int, overdue: int}>
     */
    public function projectWorkload(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT issues.assignee_id, COALESCE(users.name, 'Unassigned') AS assignee_name,
                    issues.status, COUNT(*) AS issue_count,
                    SUM(issues.is_blocked = 1) AS blocked_count,
                    SUM(issues.due_date IS NOT NULL AND issues.due_date < CURRENT_DATE) AS overdue_count
             FROM issues
             LEFT JOIN users ON users.workspace_id = issues.workspace_id AND users.id = issues.assignee_id
             WHERE issues.workspace_id = :workspace_id AND issues.project_id = :project_id
               AND issues.deleted_at IS NULL
               AND issues.status IN ('backlog', 'todo', 'doing', 'testing')
             GROUP BY issues.assignee_id, users.name, issues.status
             ORDER BY COALESCE(users.name, 'Unassigned'), issues.assignee_id,
                      FIELD(issues.status, 'backlog', 'todo', 'doing', 'testing')"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);

        /** @var array<string, array{
         *     assignee_id: int|null,
         *     assignee_name: string,
         *     backlog: int,
         *     todo: int,
         *     doing: int,
         *     testing: int,
         *     total: int,
         *     blocked: int,
         *     overdue: int
         * }> $workload
         */
        $workload = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $result) {
            $assigneeId = $result['assignee_id'] === null ? null : (int) $result['assignee_id'];
            $key = $assigneeId === null ? 'unassigned' : (string) $assigneeId;
            if (!isset($workload[$key])) {
                $workload[$key] = [
                    'assignee_id' => $assigneeId,
                    'assignee_name' => (string) $result['assignee_name'],
                    'backlog' => 0,
                    'todo' => 0,
                    'doing' => 0,
                    'testing' => 0,
                    'total' => 0,
                    'blocked' => 0,
                    'overdue' => 0,
                ];
            }
            $issueCount = (int) $result['issue_count'];
            $status = match ((string) $result['status']) {
                'backlog' => 'backlog',
                'todo' => 'todo',
                'doing' => 'doing',
                'testing' => 'testing',
                default => throw new \LogicException('Unexpected issue status in project workload.'),
            };
            $workload[$key][$status] = $issueCount;
            $workload[$key]['total'] += $issueCount;
            $workload[$key]['blocked'] += (int) $result['blocked_count'];
            $workload[$key]['overdue'] += (int) $result['overdue_count'];
        }
        return array_values($workload);
    }

    /**
     * @return list<array{week_start: string, completed_count: int}>
     */
    public function completedByWeek(int $workspaceId, int $projectId, string $from, string $to): array
    {
        $statement = $this->pdo->prepare(
            "SELECT DATE_FORMAT(DATE_SUB(DATE(history.created_at), INTERVAL WEEKDAY(history.created_at) DAY), '%Y-%m-%d') AS week_start,
                    COUNT(DISTINCT history.issue_id) AS completed_count
             FROM issue_status_history history
             INNER JOIN issues ON issues.workspace_id = history.workspace_id AND issues.id = history.issue_id
             WHERE history.workspace_id = :workspace_id AND issues.project_id = :project_id
               AND issues.deleted_at IS NULL AND issues.is_ongoing = 0 AND issues.status <> 'cancelled'
               AND history.to_status = 'done' AND history.created_at >= :from AND history.created_at <= :to
             GROUP BY week_start ORDER BY week_start"
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'from' => $from,
            'to' => $to,
        ]);
        /** @var list<array{week_start: mixed, completed_count: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $row): array => [
            'week_start' => (string) $row['week_start'],
            'completed_count' => (int) $row['completed_count'],
        ], $rows);
    }

    public function unlinkMilestone(int $workspaceId, int $projectId, int $milestoneId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE issues target
             INNER JOIN (
                SELECT moving.id,
                       baseline.max_sort_order
                           + ROW_NUMBER() OVER (ORDER BY moving.sort_order, moving.id) AS new_sort_order
                FROM issues moving
                CROSS JOIN (
                    SELECT COALESCE(MAX(sort_order), 0) AS max_sort_order FROM issues
                    WHERE workspace_id = :base_workspace_id AND project_id = :base_project_id
                      AND milestone_id IS NULL
                ) baseline
                WHERE moving.workspace_id = :moving_workspace_id
                  AND moving.project_id = :moving_project_id AND moving.milestone_id = :moving_milestone_id
             ) ranked ON ranked.id = target.id
             SET target.milestone_id = NULL, target.sort_order = ranked.new_sort_order
             WHERE target.workspace_id = :target_workspace_id AND target.project_id = :target_project_id
               AND target.milestone_id = :target_milestone_id'
        );
        $statement->execute([
            'base_workspace_id' => $workspaceId,
            'base_project_id' => $projectId,
            'moving_workspace_id' => $workspaceId,
            'moving_project_id' => $projectId,
            'moving_milestone_id' => $milestoneId,
            'target_workspace_id' => $workspaceId,
            'target_project_id' => $projectId,
            'target_milestone_id' => $milestoneId,
        ]);
        if ($statement->rowCount() > 0) $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
    }

    /** @return list<array{id: int, title: string, description: string, status: string, milestone_id: int|null, milestone_name: string|null}> */
    public function sharedItems(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT i.id, i.title, i.description, i.status, i.milestone_id, m.name AS milestone_name
             FROM issues i LEFT JOIN milestones m
               ON m.workspace_id = i.workspace_id AND m.id = i.milestone_id
             WHERE i.workspace_id = :workspace_id AND i.project_id = :project_id AND i.is_shared = 1
               AND i.is_ongoing = 0 AND i.deleted_at IS NULL AND i.status <> 'cancelled'
             ORDER BY FIELD(i.status, 'backlog', 'todo', 'doing', 'testing', 'done'), i.id DESC"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        /** @var list<array{id: mixed, title: mixed, description: mixed, status: mixed, milestone_id: mixed, milestone_name: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['milestone_id'] = $row['milestone_id'] === null ? null : (int) $row['milestone_id'];
        }
        unset($row);
        return $rows;
    }

    /** @return array{progress: array{done: int, total: int}, milestones: array<int, array{done: int, total: int}>} */
    public function sharedProgressSummary(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT milestone_id, COUNT(*) AS total, SUM(status = 'done') AS done,
                    SUM(COUNT(*)) OVER () AS overall_total,
                    SUM(SUM(status = 'done')) OVER () AS overall_done
             FROM issues
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND is_shared = 1
               AND is_ongoing = 0 AND deleted_at IS NULL AND status <> 'cancelled'
             GROUP BY milestone_id"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        $overallProgress = null;
        $milestoneProgress = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $overallProgress = [
                'done' => (int) ($row['overall_done'] ?? 0),
                'total' => (int) ($row['overall_total'] ?? 0),
            ];
            if ($row['milestone_id'] !== null) {
                $milestoneProgress[(int) $row['milestone_id']] = [
                    'done' => (int) ($row['done'] ?? 0),
                    'total' => (int) $row['total'],
                ];
            }
        }
        return [
            'progress' => $overallProgress ?? ['done' => 0, 'total' => 0],
            'milestones' => $milestoneProgress,
        ];
    }

    /** @return list<array{id: int, title: mixed, description: mixed}> */
    public function pendingSharedApprovals(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT id, title, description FROM issues
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND is_shared = 1
               AND is_ongoing = 0 AND deleted_at IS NULL AND status <> 'cancelled'
               AND approval_requested_at IS NOT NULL AND approved_at IS NULL
             ORDER BY approval_requested_at, id"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        /** @var list<array{id: mixed, title: mixed, description: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            return $row;
        }, $rows);
    }

    public function completedSharedThisWeek(int $workspaceId, int $projectId): int
    {
        $statement = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT h.issue_id) FROM issue_status_history h FORCE INDEX (ix_issue_status_history_done_created)
             INNER JOIN issues i ON i.workspace_id = h.workspace_id AND i.id = h.issue_id
             WHERE h.workspace_id = :workspace_id AND i.project_id = :project_id AND i.is_shared = 1
               AND i.is_ongoing = 0 AND i.deleted_at IS NULL AND i.status <> 'cancelled' AND h.to_status = 'done'
               AND h.created_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 7 DAY)"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        return (int) $statement->fetchColumn();
    }

    /**
     * @return list<array{id: int, text: non-falsy-string, created_at: string}>
     */
    public function sharedStatusUpdates(int $workspaceId, int $projectId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT h.id, h.from_status, h.to_status, h.created_at, i.title
             FROM issue_status_history h FORCE INDEX (ix_issue_status_history_workspace_recent)
             INNER JOIN issues i ON i.workspace_id = h.workspace_id AND i.id = h.issue_id
             WHERE h.workspace_id = :workspace_id AND i.project_id = :project_id AND i.is_shared = 1
               AND i.is_ongoing = 0 AND i.deleted_at IS NULL AND i.status <> 'cancelled'
             ORDER BY h.id DESC LIMIT 10"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'project_id' => $projectId]);
        /** @var list<array{id: mixed, from_status: mixed, to_status: mixed, created_at: mixed, title: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            $label = match ($row['to_status']) {
                'backlog' => 'planned', 'todo' => 'to do', 'doing' => 'in progress', 'testing' => 'testing', 'done' => 'done', 'cancelled' => 'cancelled',
                default => 'updated',
            };
            $text = $row['to_status'] === 'done'
                ? 'Completed: ' . $row['title']
                : 'Updated: ' . $row['title'] . ' (' . $label . ')';
            return ['id' => (int) $row['id'], 'text' => $text, 'created_at' => (string) $row['created_at']];
        }, $rows);
    }

    /**
     * @return array{total_count: int, updates: list<array{id: int, text: non-falsy-string, created_at: string}>}
     */
    public function sharedStatusUpdatesBetween(int $workspaceId, int $projectId, string $from, string $to): array
    {
        $until = (new DateTimeImmutable($to, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d 00:00:00');
        $statement = $this->pdo->prepare(
            "SELECT h.id, h.to_status, h.created_at, i.title, COUNT(*) OVER() AS total_count
             FROM issue_status_history h FORCE INDEX (ix_issue_status_history_workspace_recent)
             INNER JOIN issues i ON i.workspace_id = h.workspace_id AND i.id = h.issue_id
             WHERE h.workspace_id = :workspace_id AND i.project_id = :project_id AND i.is_shared = 1
               AND i.is_ongoing = 0 AND i.deleted_at IS NULL AND i.status <> 'cancelled'
               AND h.created_at >= :from_at AND h.created_at < :until_at
             ORDER BY h.id DESC LIMIT 5"
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'from_at' => $from . ' 00:00:00',
            'until_at' => $until,
        ]);
        /** @var list<array{id: mixed, to_status: mixed, created_at: mixed, title: mixed, total_count: mixed}> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $totalCount = $rows === [] ? 0 : (int) $rows[0]['total_count'];
        $updates = array_map(static function (array $row): array {
            $label = match ($row['to_status']) {
                'backlog' => 'planned', 'todo' => 'to do', 'doing' => 'in progress', 'testing' => 'testing', 'done' => 'done', 'cancelled' => 'cancelled',
                default => 'updated',
            };
            $text = $row['to_status'] === 'done'
                ? 'Completed: ' . $row['title']
                : 'Updated: ' . $row['title'] . ' (' . $label . ')';
            return ['id' => (int) $row['id'], 'text' => $text, 'created_at' => (string) $row['created_at']];
        }, $rows);

        return ['total_count' => $totalCount, 'updates' => $updates];
    }

    /** @return array{project_id: int, title: string, created_by: int, is_shared: bool, is_ongoing: bool, approval_requested_at: string|null, approved_at: string|null, status: string}|null */
    public function approvalIssue(int $workspaceId, int $issueId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT project_id, title, created_by, is_shared, is_ongoing, approval_requested_at, approved_at, status
             FROM issues WHERE workspace_id = :workspace_id AND id = :id
             AND deleted_at IS NULL LIMIT 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $issueId]);
        /** @var array{project_id: mixed, title: mixed, created_by: mixed, is_shared: mixed, is_ongoing: mixed, approval_requested_at: mixed, approved_at: mixed, status: mixed}|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        return [
            'project_id' => (int) $row['project_id'],
            'title' => (string) $row['title'],
            'created_by' => (int) $row['created_by'],
            'is_shared' => (bool) $row['is_shared'],
            'is_ongoing' => (bool) $row['is_ongoing'],
            'approval_requested_at' => $row['approval_requested_at'] === null ? null : (string) $row['approval_requested_at'],
            'approved_at' => $row['approved_at'] === null ? null : (string) $row['approved_at'],
            'status' => (string) $row['status'],
        ];
    }

    public function approve(int $workspaceId, int $issueId, int $approverId): bool
    {
        $statement = $this->pdo->prepare(
            "UPDATE issues SET approved_by = :approver_id, approved_at = CURRENT_TIMESTAMP
             WHERE workspace_id = :workspace_id AND id = :id AND is_shared = 1 AND deleted_at IS NULL
               AND is_ongoing = 0 AND approval_requested_at IS NOT NULL
               AND approved_at IS NULL AND status <> 'cancelled'"
        );
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $issueId, 'approver_id' => $approverId]);
        $changed = $statement->rowCount() === 1;
        if ($changed) {
            $projectId = $this->projectIdForIssue($workspaceId, $issueId);
            if ($projectId !== null) $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
        }
        return $changed;
    }

    public function delete(int $workspaceId, int $issueId): bool
    {
        $projectId = $this->projectIdForIssue($workspaceId, $issueId);
        if ($projectId === null) return false;
        $statement = $this->pdo->prepare('DELETE FROM issues WHERE workspace_id = :workspace_id AND id = :id');
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $issueId]);
        $deleted = $statement->rowCount() > 0;
        if ($deleted) $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
        return $deleted;
    }

    public function unassignMember(int $workspaceId, int $projectId, int $userId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE issues SET assignee_id = NULL
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND assignee_id = :user_id'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'user_id' => $userId,
        ]);
        if ($statement->rowCount() > 0) $this->bumpProjectRevisions($workspaceId, $projectId, true, true, true);
    }

    public function bumpDiscussionRevision(int $workspaceId, int $projectId): void
    {
        $this->bumpProjectRevisions($workspaceId, $projectId, true, false, true);
    }

    public function bumpTaskCollectionRevision(int $workspaceId, int $projectId): void
    {
        $this->bumpProjectRevisions($workspaceId, $projectId, false, false, true);
    }

    private function projectIdForIssue(int $workspaceId, int $issueId): ?int
    {
        $statement = $this->pdo->prepare(
            'SELECT project_id FROM issues WHERE workspace_id = :workspace_id AND id = :id LIMIT 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $issueId]);
        $projectId = $statement->fetchColumn();
        return $projectId === false ? null : (int) $projectId;
    }

    private function bumpProjectRevisions(
        int $workspaceId,
        int $projectId,
        bool $active,
        bool $deleted,
        bool $tasks,
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO project_issue_revisions
                (workspace_id, project_id, active_revision, deleted_revision, task_revision)
             VALUES (:workspace_id, :project_id, :active_revision, :deleted_revision, :task_revision)
             ON DUPLICATE KEY UPDATE
                active_revision = active_revision + VALUES(active_revision),
                deleted_revision = deleted_revision + VALUES(deleted_revision),
                task_revision = task_revision + VALUES(task_revision)'
        );
        $statement->execute([
            'workspace_id' => $workspaceId,
            'project_id' => $projectId,
            'active_revision' => $active ? 1 : 0,
            'deleted_revision' => $deleted ? 1 : 0,
            'task_revision' => $tasks ? 1 : 0,
        ]);
    }

    /**
     * @param array<array-key, int> $ids
     * @return array{string, array<string, int>}
     */
    private static function idFilter(array $ids, string $prefix): array
    {
        $placeholders = [];
        $parameters = [];
        foreach (array_values($ids) as $index => $id) {
            $name = $prefix . '_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $id;
        }
        return [implode(', ', $placeholders), $parameters];
    }

    /**
     * @param IssueRow $issue
     * @return Issue
     */
    private static function normalize(array $issue): array
    {
        foreach (['id', 'workspace_id', 'project_id', 'created_by', 'sort_order', 'discussion_count'] as $field) {
            if ($field === 'discussion_count' && !array_key_exists($field, $issue)) {
                $issue[$field] = 0;
            }
            // These are the numeric fields named in the loop above.
            // @phpstan-ignore offsetAccess.notFound
            $issue[$field] = (int) $issue[$field];
        }
        $issue['assignee_id'] = $issue['assignee_id'] === null ? null : (int) $issue['assignee_id'];
        $issue['is_shared'] = (bool) $issue['is_shared'];
        $issue['is_ongoing'] = (bool) ($issue['is_ongoing'] ?? false);
        $issue['is_blocked'] = (bool) ($issue['is_blocked'] ?? false);
        $issue['blocked_at'] = ($issue['blocked_at'] ?? null) === null ? null : (string) $issue['blocked_at'];
        $issue['blocking_reason'] = ($issue['blocking_reason'] ?? null) === null ? null : (string) $issue['blocking_reason'];
        $issue['milestone_id'] = $issue['milestone_id'] === null ? null : (int) $issue['milestone_id'];
        $issue['priority'] = (string) $issue['priority'];
        $issue['due_date'] = $issue['due_date'] === null ? null : (string) $issue['due_date'];
        foreach (['context', 'expected_outcome', 'acceptance_criteria'] as $field) {
            $issue[$field] = $issue[$field] === null ? '' : (string) $issue[$field];
        }
        $issue['approved_by'] = $issue['approved_by'] === null ? null : (int) $issue['approved_by'];
        foreach (['source_channel_id', 'source_message_id'] as $field) {
            $issue[$field] = $issue[$field] === null ? null : (int) $issue[$field];
        }
        return $issue;
    }

    /**
     * @param AgentIssueRow $issue
     * @return AgentIssue
     */
    private static function normalizeAgent(array $issue): array
    {
        foreach (['id', 'workspace_id', 'project_id'] as $field) {
            $issue[$field] = (int) $issue[$field];
        }
        $issue['milestone_id'] = $issue['milestone_id'] === null ? null : (int) $issue['milestone_id'];
        $issue['is_ongoing'] = (bool) $issue['is_ongoing'];
        $issue['priority'] = (string) $issue['priority'];
        $issue['due_date'] = $issue['due_date'] === null ? null : (string) $issue['due_date'];
        $issue['type'] = (string) $issue['type'];
        foreach (['context', 'expected_outcome', 'acceptance_criteria'] as $field) {
            $issue[$field] = $issue[$field] === null ? '' : (string) $issue[$field];
        }
        $issue['milestone_name'] = $issue['milestone_name'] === null ? null : (string) $issue['milestone_name'];
        return $issue;
    }
}
