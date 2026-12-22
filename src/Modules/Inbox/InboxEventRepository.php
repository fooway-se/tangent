<?php

declare(strict_types=1);

namespace Tangent\Modules\Inbox;

use PDO;

/**
 * @phpstan-type InboxEventDbRow array{id: mixed, type: mixed, actor_name: string, summary: string, detail: string|null, project_id: mixed, project_name: string, issue_id: mixed, message_id: mixed, read: mixed, done: mixed, created_at: string}
 * @phpstan-type InboxEvent array{id: int, type: string, actor_name: string, summary: string, detail: string|null, project_id: int, project_name: string, issue_id: int|null, message_id: int|null, read: bool, done: bool, created_at: string}
 */
final class InboxEventRepository
{
    public const EVENT_PAGE_SIZE = 50;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param list<int> $recipientIds */
    public function record(
        int $workspaceId,
        array $recipientIds,
        ?int $actorId,
        string $type,
        int $projectId,
        ?int $issueId,
        ?int $messageId,
        string $summary,
        ?string $detail,
    ): void {
        $recipients = array_values(array_filter(
            array_unique(array_map('intval', $recipientIds)),
            static fn (int $recipientId): bool => $recipientId !== $actorId,
        ));
        if ($recipients === []) return;

        $summary = mb_substr($summary, 0, 200, 'UTF-8');
        $detail = $detail === null ? null : mb_substr($detail, 0, 500, 'UTF-8');
        foreach (array_chunk($recipients, 200) as $chunkIndex => $chunk) {
            $rows = [];
            $parameters = [];
            foreach ($chunk as $index => $recipientId) {
                $rowIndex = $chunkIndex * 200 + $index;
                $rows[] = '(:workspace_id_' . $rowIndex . ', :recipient_id_' . $rowIndex . ', :actor_id_' . $rowIndex
                    . ', :event_type_' . $rowIndex . ', :project_id_' . $rowIndex . ', :issue_id_' . $rowIndex
                    . ', :message_id_' . $rowIndex . ', :summary_' . $rowIndex . ', :detail_' . $rowIndex . ')';
                $parameters['workspace_id_' . $rowIndex] = $workspaceId;
                $parameters['recipient_id_' . $rowIndex] = $recipientId;
                $parameters['actor_id_' . $rowIndex] = $actorId;
                $parameters['event_type_' . $rowIndex] = $type;
                $parameters['project_id_' . $rowIndex] = $projectId;
                $parameters['issue_id_' . $rowIndex] = $issueId;
                $parameters['message_id_' . $rowIndex] = $messageId;
                $parameters['summary_' . $rowIndex] = $summary;
                $parameters['detail_' . $rowIndex] = $detail;
            }

            $statement = $this->pdo->prepare(
                'INSERT INTO inbox_events
                    (workspace_id, recipient_id, actor_id, event_type, project_id, issue_id, message_id, summary, detail)
                 VALUES ' . implode(', ', $rows)
            );
            $statement->execute($parameters);
        }
    }

    /** @param list<array{id: int, title: string}> $issues */
    /** @param list<array{id: int, title: string, ...}> $issues */
    public function recordAssignedBatch(int $workspaceId, int $projectId, int $actorId, int $recipientId, array $issues): void
    {
        if ($issues === [] || $recipientId === $actorId) return;

        $rows = [];
        $parameters = [];
        foreach (array_values($issues) as $index => $issue) {
            $rows[] = '(:workspace_id_' . $index . ', :recipient_id_' . $index . ', :actor_id_' . $index
                . ', :event_type_' . $index . ', :project_id_' . $index . ', :issue_id_' . $index
                . ', NULL, :summary_' . $index . ', :detail_' . $index . ')';
            $parameters['workspace_id_' . $index] = $workspaceId;
            $parameters['recipient_id_' . $index] = $recipientId;
            $parameters['actor_id_' . $index] = $actorId;
            $parameters['event_type_' . $index] = 'assigned';
            $parameters['project_id_' . $index] = $projectId;
            $parameters['issue_id_' . $index] = (int) $issue['id'];
            $parameters['summary_' . $index] = 'assigned you an issue';
            $parameters['detail_' . $index] = mb_substr((string) $issue['title'], 0, 500, 'UTF-8');
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO inbox_events
                (workspace_id, recipient_id, actor_id, event_type, project_id, issue_id, message_id, summary, detail)
             VALUES ' . implode(', ', $rows)
        );
        $statement->execute($parameters);
    }

    public function removeForIssue(int $workspaceId, int $issueId): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM inbox_events WHERE workspace_id = :workspace_id AND issue_id = :issue_id'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'issue_id' => $issueId]);
    }

    /** @param list<int> $projectIds @return list<InboxEvent> */
    /**
     * @param list<int> $projectIds
     * @return list<InboxEvent>
     */
    public function listForUser(int $workspaceId, int $userId, array $projectIds): array
    {
        if ($projectIds === []) return [];
        [$filter, $parameters] = self::idFilter($projectIds, 'project');
        $statement = $this->pdo->prepare(
            'SELECT e.id, e.event_type AS type, COALESCE(actor.name, \'\') AS actor_name,
                    e.summary, e.detail, e.project_id, p.name AS project_name, e.issue_id, e.message_id,
                    e.read_at IS NOT NULL AS `read`, e.done_at IS NOT NULL AS done, e.created_at
             FROM inbox_events e
             INNER JOIN projects p ON p.workspace_id = e.workspace_id AND p.id = e.project_id AND p.purge_after IS NULL
             LEFT JOIN users actor ON actor.workspace_id = e.workspace_id AND actor.id = e.actor_id
             WHERE e.workspace_id = :workspace_id AND e.recipient_id = :recipient_id
               AND e.project_id IN (' . $filter . ')
             ORDER BY e.id DESC LIMIT 200'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'recipient_id' => $userId, ...$parameters]);
        /** @var list<InboxEventDbRow> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::normalize(...), $rows);
    }

    /**
     * @param list<int> $projectIds
     * @return array{events: list<InboxEvent>, has_more: bool, next_cursor: int|null, counts: array{unread: int, mentions: int}}
     */
    public function listPageForUser(int $workspaceId, int $userId, array $projectIds, string $tab, ?int $beforeId): array
    {
        if ($projectIds === []) {
            return ['events' => [], 'has_more' => false, 'next_cursor' => null, 'counts' => ['unread' => 0, 'mentions' => 0]];
        }
        [$filter, $parameters] = self::idFilter($projectIds, 'project');
        $tabFilter = match ($tab) {
            'unread' => 'e.read_at IS NULL AND e.done_at IS NULL',
            'all' => 'e.done_at IS NULL',
            'mentions' => 'e.event_type = \'mention\' AND e.done_at IS NULL',
            'done' => 'e.done_at IS NOT NULL',
            default => throw new \InvalidArgumentException('Unsupported inbox tab.'),
        };
        $cursorFilter = $beforeId === null ? '' : ' AND e.id < :before_id';
        if ($beforeId !== null) $parameters['before_id'] = $beforeId;
        $statement = $this->pdo->prepare(
            'SELECT e.id, e.event_type AS type, COALESCE(actor.name, \'\') AS actor_name,
                    e.summary, e.detail, e.project_id, p.name AS project_name, e.issue_id, e.message_id,
                    e.read_at IS NOT NULL AS `read`, e.done_at IS NOT NULL AS done, e.created_at
             FROM inbox_events e
             INNER JOIN projects p ON p.workspace_id = e.workspace_id AND p.id = e.project_id AND p.purge_after IS NULL
             LEFT JOIN users actor ON actor.workspace_id = e.workspace_id AND actor.id = e.actor_id
             WHERE e.workspace_id = :workspace_id AND e.recipient_id = :recipient_id
               AND e.project_id IN (' . $filter . ') AND ' . $tabFilter . $cursorFilter . '
             ORDER BY e.id DESC LIMIT ' . (self::EVENT_PAGE_SIZE + 1)
        );
        $statement->execute(['workspace_id' => $workspaceId, 'recipient_id' => $userId, ...$parameters]);
        /** @var list<InboxEventDbRow> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($rows) > self::EVENT_PAGE_SIZE;
        if ($hasMore) array_pop($rows);
        $events = array_map(self::normalize(...), $rows);
        $nextCursor = $hasMore && $events !== [] ? $events[array_key_last($events)]['id'] : null;

        $counts = $this->countsForUser($workspaceId, $userId, $projectIds);
        /** @var array{unread: int, mentions: int} $counts */
        return ['events' => $events, 'has_more' => $hasMore, 'next_cursor' => $nextCursor, 'counts' => $counts];
    }

    /** @param list<int> $projectIds @return array{unread: int, mentions: int}
     *  @return array{unread: int, mentions: int} */
    private function countsForUser(int $workspaceId, int $userId, array $projectIds): array
    {
        [$filter, $parameters] = self::idFilter($projectIds, 'count_project');
        $statement = $this->pdo->prepare(
            'SELECT COALESCE(SUM(e.read_at IS NULL AND e.done_at IS NULL), 0) AS unread_count,
                    COALESCE(SUM(e.event_type = \'mention\' AND e.done_at IS NULL), 0) AS mention_count
             FROM inbox_events e
             INNER JOIN projects p ON p.workspace_id = e.workspace_id AND p.id = e.project_id AND p.purge_after IS NULL
             WHERE e.workspace_id = :workspace_id AND e.recipient_id = :recipient_id
               AND e.project_id IN (' . $filter . ')'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'recipient_id' => $userId, ...$parameters]);
        $counts = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['unread' => (int) ($counts['unread_count'] ?? 0), 'mentions' => (int) ($counts['mention_count'] ?? 0)];
    }

    /**
     * @param array<string, mixed> $changes
     * @param list<int> $projectIds
     * @return non-empty-array<string, bool|int|string|null>|null
     */
    public function updateForUser(int $workspaceId, int $userId, int $eventId, array $changes, array $projectIds): ?array
    {
        if ($projectIds === []) return null;
        [$filter, $parameters] = self::idFilter($projectIds, 'project');
        $sets = [];
        if (array_key_exists('read', $changes)) $sets[] = 'read_at = IF(:read_value = 1, COALESCE(read_at, CURRENT_TIMESTAMP), NULL)';
        if (array_key_exists('done', $changes)) $sets[] = 'done_at = IF(:done_value = 1, COALESCE(done_at, CURRENT_TIMESTAMP), NULL)';
        $statement = $this->pdo->prepare(
            'UPDATE inbox_events SET ' . implode(', ', $sets) . '
             WHERE workspace_id = :workspace_id AND recipient_id = :recipient_id AND id = :id
               AND project_id IN (' . $filter . ')'
        );
        $values = ['workspace_id' => $workspaceId, 'recipient_id' => $userId, 'id' => $eventId, ...$parameters];
        if (array_key_exists('read', $changes)) $values['read_value'] = $changes['read'] ? 1 : 0;
        if (array_key_exists('done', $changes)) $values['done_value'] = $changes['done'] ? 1 : 0;
        $statement->execute($values);
        return $this->findForUser($workspaceId, $userId, $eventId, $projectIds);
    }

    /** @param list<int> $projectIds */
    public function markAllRead(int $workspaceId, int $userId, array $projectIds): void
    {
        if ($projectIds === []) return;
        [$filter, $parameters] = self::idFilter($projectIds, 'project');
        $statement = $this->pdo->prepare(
            'UPDATE inbox_events FORCE INDEX (ix_inbox_unread_by_project) SET read_at = CURRENT_TIMESTAMP
             WHERE workspace_id = :workspace_id AND recipient_id = :recipient_id AND read_at IS NULL
               AND project_id IN (' . $filter . ')'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'recipient_id' => $userId, ...$parameters]);
    }

    /** @param list<int> $projectIds @return InboxEvent|null */
    /** @param list<int> $projectIds @return InboxEvent|null
     *  @return non-empty-array<string, bool|int|string|null>|null */
    private function findForUser(int $workspaceId, int $userId, int $eventId, array $projectIds): ?array
    {
        [$filter, $parameters] = self::idFilter($projectIds, 'project');
        $statement = $this->pdo->prepare(
            'SELECT e.id, e.event_type AS type, COALESCE(actor.name, \'\') AS actor_name,
                    e.summary, e.detail, e.project_id, p.name AS project_name, e.issue_id, e.message_id,
                    e.read_at IS NOT NULL AS `read`, e.done_at IS NOT NULL AS done, e.created_at
             FROM inbox_events e
             INNER JOIN projects p ON p.workspace_id = e.workspace_id AND p.id = e.project_id AND p.purge_after IS NULL
             LEFT JOIN users actor ON actor.workspace_id = e.workspace_id AND actor.id = e.actor_id
             WHERE e.workspace_id = :workspace_id AND e.recipient_id = :recipient_id AND e.id = :id
               AND e.project_id IN (' . $filter . ')
             LIMIT 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'recipient_id' => $userId, 'id' => $eventId, ...$parameters]);
        /** @var InboxEventDbRow|false $event */
        $event = $statement->fetch(PDO::FETCH_ASSOC);
        return $event === false ? null : self::normalize($event);
    }

    /**
     * @param list<int> $ids
     * @return array{0: string, 1: array<string, int>}
     */
    private static function idFilter(array $ids, string $prefix): array
    {
        $placeholders = [];
        $parameters = [];
        foreach (array_values(array_unique($ids)) as $index => $id) {
            $name = $prefix . '_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $id;
        }
        return [implode(', ', $placeholders), $parameters];
    }

    /**
     * @param InboxEventDbRow $event
     * @return InboxEvent
     */
    private static function normalize(array $event): array
    {
        foreach (['id', 'project_id'] as $field) $event[$field] = (int) $event[$field];
        foreach (['issue_id', 'message_id'] as $field) $event[$field] = $event[$field] === null ? null : (int) $event[$field];
        $event['read'] = (bool) $event['read'];
        $event['done'] = (bool) $event['done'];
        return $event;
    }
}
