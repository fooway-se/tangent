<?php

declare(strict_types=1);

namespace Tangent\Modules\Issues;

use Tangent\Core\ApiException;
use Tangent\Core\AuthenticatedUser;
use Tangent\Core\Permissions;
use Tangent\Modules\Chat\ChatService;
use Tangent\Modules\Inbox\InboxEvents;
use Tangent\Modules\Projects\MilestoneRepository;
use Tangent\Modules\Projects\ProjectLifecycle;
use Tangent\Modules\Projects\ProjectRepository;
use PDO;
use Throwable;

/** @phpstan-import-type IssueUpdate from IssueRepository */
final class IssuesService
{
    private const ISSUE_TYPES = ['task', 'bug', 'feature', 'research', 'maintenance'];
    private const ISSUE_PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    public function __construct(
        private readonly IssueRepository $issues,
        private readonly ProjectRepository $projects,
        private readonly ChatService $chat,
        private readonly InboxEvents $inboxEvents,
        private readonly PDO $pdo,
        private readonly MilestoneRepository $milestones,
        private readonly IssueDiscussionRepository $discussion,
    ) {
    }

    /**
     * @return list<non-empty-array<string, bool|int|string|null>>
     */
    public function list(AuthenticatedUser $user, int $projectId): array
    {
        $this->requireProjectAccess($user, $projectId, 'issues.read');
        return $this->issues->listForProject($user->workspaceId, $projectId);
    }

    public function statisticsRevision(AuthenticatedUser $user, int $projectId): int
    {
        $this->requireProjectAccess($user, $projectId, 'issues.stats');
        return $this->issues->projectListRevision($user->workspaceId, $projectId);
    }

    /**
     * @return array{summary: array{total: int, open: int, done: int, blocked: int, overdue: int}, workload: list<array{assignee_id: int|null, assignee_name: string, backlog: int, todo: int, doing: int, testing: int, total: int, blocked: int, overdue: int}>, completed_by_week: non-empty-list<array{week_start: non-falsy-string, completed_count: int}>}
     */
    public function statistics(AuthenticatedUser $user, int $projectId): array
    {
        $this->requireProjectAccess($user, $projectId, 'issues.stats');
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $currentWeekStart = $now->modify('monday this week')->setTime(0, 0);
        $firstWeekStart = $currentWeekStart->modify('-7 weeks');
        $weeklyCompletions = [];
        foreach ($this->issues->completedByWeek(
            $user->workspaceId,
            $projectId,
            $firstWeekStart->format('Y-m-d H:i:s'),
            $now->format('Y-m-d H:i:s'),
        ) as $week) {
            $weeklyCompletions[$week['week_start']] = $week['completed_count'];
        }

        $completedByWeek = [];
        for ($index = 0; $index < 8; $index++) {
            $weekStart = $firstWeekStart->modify('+' . $index . ' weeks')->format('Y-m-d');
            $completedByWeek[] = [
                'week_start' => $weekStart,
                'completed_count' => $weeklyCompletions[$weekStart] ?? 0,
            ];
        }

        return [
            'summary' => $this->issues->projectStatistics($user->workspaceId, $projectId),
            'workload' => $this->issues->projectWorkload($user->workspaceId, $projectId),
            'completed_by_week' => $completedByWeek,
        ];
    }

    /**
     * @return list<array{id: int, project_id: int, project_name: string, title: string, blocked_at: string, blocking_reason: string|null}>
     */
    public function blockedIssuesForNotifications(int $workspaceId, \DateTimeImmutable $cutoff): array
    {
        return $this->issues->blockedForNotifications(
            $workspaceId,
            $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        );
    }

    public function listRevision(AuthenticatedUser $user, int $projectId): int
    {
        $this->requireProjectAccess($user, $projectId, 'issues.read');
        return $this->issues->projectListRevision($user->workspaceId, $projectId);
    }

    public function bumpTaskCollectionRevision(int $workspaceId, int $projectId): void
    {
        $this->issues->bumpTaskCollectionRevision($workspaceId, $projectId);
    }

    /**
     * @return list<array{id: int, from_status: string|null, to_status: string, actor_name: string, created_at: string}>
     */
    public function statusHistory(AuthenticatedUser $user, int $issueId): array
    {
        $issue = $this->issues->find($user->workspaceId, $issueId);
        if ($issue === null) {
            throw new ApiException(404, 'not_found', 'The issue was not found.');
        }
        $this->requireProjectAccess($user, $issue['project_id'], 'issues.read');
        return $this->issues->statusHistory($user->workspaceId, $issueId);
    }

    /** @return list<array<string, mixed>> */
    public function discussion(AuthenticatedUser $user, int $issueId): array
    {
        $issue = $this->issues->find($user->workspaceId, $issueId);
        if ($issue === null) throw new ApiException(404, 'not_found', 'The issue was not found.');
        $this->requireProjectAccess($user, $issue['project_id'], 'issues.read');
        return $this->discussion->listForIssue($user->workspaceId, $issueId);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function addDiscussionMessage(AuthenticatedUser $user, int $issueId, array $input): array
    {
        $issue = $this->issues->find($user->workspaceId, $issueId);
        if ($issue === null) throw new ApiException(404, 'not_found', 'The issue was not found.');
        $this->requireProjectAccess($user, $issue['project_id'], 'issues.update');

        $body = self::discussionBody($input['body'] ?? null);
        $parentId = null;
        if (array_key_exists('parent_id', $input) && $input['parent_id'] !== null) {
            if (!is_int($input['parent_id']) || $input['parent_id'] < 1) {
                throw new ApiException(422, 'validation_failed', 'parent_id must be a positive integer or null.');
            }
            $parentId = $input['parent_id'];
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            if (!$this->discussion->lockIssue($user->workspaceId, $issueId)) {
                throw new ApiException(404, 'not_found', 'The issue was not found.');
            }
            if ($parentId !== null && $this->discussion->find($user->workspaceId, $issueId, $parentId) === null) {
                throw new ApiException(404, 'not_found', 'The discussion message was not found.');
            }
            $message = $this->discussion->create($user->workspaceId, $issueId, $user->id, $parentId, $body);
            $this->issues->bumpDiscussionRevision($user->workspaceId, (int) $issue['project_id']);
            if ($ownsTransaction) $this->pdo->commit();
            return $message;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function editDiscussionMessage(
        AuthenticatedUser $user,
        int $issueId,
        int $messageId,
        array $input,
    ): array {
        $issue = $this->issues->find($user->workspaceId, $issueId);
        if ($issue === null) throw new ApiException(404, 'not_found', 'The issue was not found.');
        $this->requireProjectAccess($user, $issue['project_id'], 'issues.update');
        $body = self::discussionBody($input['body'] ?? null);

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            if (!$this->discussion->lockIssue($user->workspaceId, $issueId)) {
                throw new ApiException(404, 'not_found', 'The issue was not found.');
            }
            $message = $this->discussion->find($user->workspaceId, $issueId, $messageId);
            if ($message === null) throw new ApiException(404, 'not_found', 'The discussion message was not found.');
            $this->requireDiscussionMessageAuthor($message, $user);
            $this->requireLastDiscussionMessage($user->workspaceId, $issueId, $messageId);

            $updated = $this->discussion->updateBody($user->workspaceId, $issueId, $messageId, $body);
            $this->issues->bumpDiscussionRevision($user->workspaceId, (int) $issue['project_id']);
            if ($ownsTransaction) $this->pdo->commit();
            return $updated;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function deleteDiscussionMessage(AuthenticatedUser $user, int $issueId, int $messageId): void
    {
        $issue = $this->issues->find($user->workspaceId, $issueId);
        if ($issue === null) throw new ApiException(404, 'not_found', 'The issue was not found.');
        $this->requireProjectAccess($user, $issue['project_id'], 'issues.update');

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            if (!$this->discussion->lockIssue($user->workspaceId, $issueId)) {
                throw new ApiException(404, 'not_found', 'The issue was not found.');
            }
            $message = $this->discussion->find($user->workspaceId, $issueId, $messageId);
            if ($message === null) throw new ApiException(404, 'not_found', 'The discussion message was not found.');
            $this->requireDiscussionMessageAuthor($message, $user);
            $this->requireLastDiscussionMessage($user->workspaceId, $issueId, $messageId);

            $this->discussion->delete($user->workspaceId, $issueId, $messageId);
            $this->issues->bumpDiscussionRevision($user->workspaceId, (int) $issue['project_id']);
            if ($ownsTransaction) $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private static function discussionBody(mixed $value): string
    {
        $body = is_string($value) ? trim($value) : '';
        if ($body === '' || mb_strlen($body, 'UTF-8') > 10_000) {
            throw new ApiException(422, 'validation_failed', 'Discussion message must be between 1 and 10000 characters.');
        }
        return $body;
    }

    /** @param array{author_id: int, author_agent_id?: int|null, ...<string, mixed>} $message */
    private function requireDiscussionMessageAuthor(array $message, AuthenticatedUser $user): void
    {
        if (($message['author_agent_id'] ?? null) !== null || $message['author_id'] !== $user->id) {
            throw new ApiException(403, 'forbidden', 'Only the message author can edit or delete it.');
        }
    }

    private function requireLastDiscussionMessage(int $workspaceId, int $issueId, int $messageId): void
    {
        if ($this->discussion->hasRepliesOrLaterMessages($workspaceId, $issueId, $messageId)) {
            throw new ApiException(409, 'discussion_message_not_last', 'Only the last discussion message without replies can be changed.');
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return non-empty-array<string, bool|int|string|null>
     */
    public function create(AuthenticatedUser $user, int $projectId, array $input): array
    {
        $this->requireProjectAccess($user, $projectId, 'issues.create');
        $shareFields = ['is_shared', 'is_ongoing', 'milestone_id', 'approval_requested'];
        if (array_intersect($shareFields, array_keys($input)) !== []) {
            $this->requireProjectAccess($user, $projectId, 'issues.share');
        }
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $description = is_string($input['description'] ?? null) ? trim($input['description']) : '';
        if (mb_strlen($title, 'UTF-8') < 1 || mb_strlen($title, 'UTF-8') > 200) {
            throw new ApiException(422, 'validation_failed', 'Issue title must be between 1 and 200 characters.');
        }
        if (mb_strlen($description, 'UTF-8') > 10_000) {
            throw new ApiException(422, 'validation_failed', 'Issue description cannot exceed 10000 characters.');
        }
        $type = self::issueType($input['type'] ?? 'task');
        $priority = self::issuePriority($input['priority'] ?? 'medium');
        $dueDate = self::issueDueDate($input['due_date'] ?? null);
        $context = self::issueBriefText($input, 'context');
        $expectedOutcome = self::issueBriefText($input, 'expected_outcome');
        $acceptanceCriteria = self::issueBriefText($input, 'acceptance_criteria');
        $assigneeId = self::assigneeId($input['assignee_id'] ?? null);
        $this->requireProjectMemberAssignee($user->workspaceId, $projectId, $assigneeId);
        $milestoneId = $input['milestone_id'] ?? null;
        if ($milestoneId !== null && (!is_int($milestoneId) || $milestoneId < 1)) {
            throw new ApiException(422, 'validation_failed', 'milestone_id must be a positive integer or null.');
        }
        if ($milestoneId !== null && $this->milestones->find($user->workspaceId, $projectId, $milestoneId) === null) {
            throw new ApiException(422, 'validation_failed', 'Milestones must belong to the issue project.');
        }
        $isOngoing = $input['is_ongoing'] ?? false;
        if (!is_bool($isOngoing)) throw new ApiException(422, 'validation_failed', 'is_ongoing must be a boolean.');
        if ($isOngoing && $milestoneId !== null) {
            throw new ApiException(422, 'validation_failed', 'Ongoing issues cannot belong to a milestone.');
        }
        $isShared = $input['is_shared'] ?? false;
        if (!is_bool($isShared)) throw new ApiException(422, 'validation_failed', 'is_shared must be a boolean.');
        $approvalRequested = $input['approval_requested'] ?? false;
        if (!is_bool($approvalRequested)) {
            throw new ApiException(422, 'validation_failed', 'approval_requested must be a boolean.');
        }
        if ($approvalRequested && !$isShared) {
            throw new ApiException(422, 'validation_failed', 'Guest approval can only be requested for a shared issue.');
        }

        $sourceChannelId = null;
        $sourceMessageId = null;
        if (array_key_exists('source_message_id', $input) && $input['source_message_id'] !== null) {
            if (!is_int($input['source_message_id']) || $input['source_message_id'] < 1) {
                throw new ApiException(422, 'validation_failed', 'source_message_id must be a positive integer or null.');
            }
            $sourceContext = $this->chat->issueContext($user, $input['source_message_id']);
            if ($sourceContext['project_id'] !== $projectId) {
                throw new ApiException(422, 'validation_failed', 'The source message must belong to the issue project.');
            }
            $sourceChannelId = $sourceContext['channel_id'];
            $sourceMessageId = $sourceContext['root_message_id'];
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $issue = $this->issues->create(
                $user->workspaceId,
                $projectId,
                $title,
                $description,
                $user->id,
                $sourceChannelId,
                $sourceMessageId,
                $type,
                $assigneeId,
                $milestoneId,
                $isShared,
                $isOngoing,
                $approvalRequested,
                $priority,
                $dueDate,
                $context,
                $expectedOutcome,
                $acceptanceCriteria,
            );
            $this->inboxEvents->recordAssigned($user->workspaceId, $projectId, $user->id, $assigneeId, (int) $issue['id'], $title);
            if ($ownsTransaction) $this->pdo->commit();
            return $issue;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /**
     * @return non-empty-array<string, bool|int|string|null>
     */
    public function createFromMessage(AuthenticatedUser $user, int $messageId): array
    {
        $context = $this->chat->issueContext($user, $messageId);
        $this->requireProjectAccess($user, $context['project_id'], 'issues.create');
        $title = mb_substr(trim($context['title']), 0, 200, 'UTF-8');
        if ($title === '') {
            throw new ApiException(422, 'validation_failed', 'The source message cannot create an empty issue title.');
        }

        return $this->issues->create(
            $user->workspaceId,
            $context['project_id'],
            $title,
            '',
            $user->id,
            $context['channel_id'],
            $context['root_message_id'],
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, bool|int|string|null>
     */
    public function update(AuthenticatedUser $user, int $issueId, array $input): array
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $issue = $this->issues->find($user->workspaceId, $issueId, true);
            if ($issue === null) {
                throw new ApiException(404, 'not_found', 'The issue was not found.');
            }
            $shareFields = ['is_shared', 'is_ongoing', 'milestone_id', 'approval_requested'];
            $issueFields = [
                'title', 'description', 'status', 'type', 'assignee_id', 'priority', 'due_date',
                'context', 'expected_outcome', 'acceptance_criteria', 'is_blocked', 'blocking_reason',
            ];
            $hasShareFields = array_intersect($shareFields, array_keys($input)) !== [];
            $hasIssueFields = array_intersect($issueFields, array_keys($input)) !== [];
            if (!$hasShareFields && !$hasIssueFields) {
                throw new ApiException(422, 'validation_failed', 'At least one issue field must be supplied.');
            }
            if ($hasIssueFields) $this->requireProjectAccess($user, $issue['project_id'], 'issues.update');
            if ($hasShareFields) $this->requireProjectAccess($user, $issue['project_id'], 'issues.share');

            $updated = [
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
                'is_shared' => $issue['is_shared'],
                'is_ongoing' => $issue['is_ongoing'],
                'is_blocked' => $issue['is_blocked'],
                'blocked_at' => $issue['blocked_at'],
                'blocking_reason' => $issue['blocking_reason'],
                'milestone_id' => $issue['milestone_id'],
                'sort_order' => $issue['sort_order'],
                'approval_requested_at' => $issue['approval_requested_at'],
                'approved_by' => $issue['approved_by'],
                'approved_at' => $issue['approved_at'],
            ];
            /** @var IssueUpdate $updated */
            if (array_key_exists('title', $input)) {
                if (!is_string($input['title'])) {
                    throw new ApiException(422, 'validation_failed', 'Issue title must be text.');
                }
                $updated['title'] = trim($input['title']);
            }
            if (mb_strlen($updated['title'], 'UTF-8') < 1 || mb_strlen($updated['title'], 'UTF-8') > 200) {
                throw new ApiException(422, 'validation_failed', 'Issue title must be between 1 and 200 characters.');
            }
            if (array_key_exists('description', $input)) {
                if (!is_string($input['description'])) {
                    throw new ApiException(422, 'validation_failed', 'Issue description must be text.');
                }
                $updated['description'] = trim($input['description']);
            }
            if (mb_strlen($updated['description'], 'UTF-8') > 10_000) {
                throw new ApiException(422, 'validation_failed', 'Issue description cannot exceed 10000 characters.');
            }
            foreach (['context', 'expected_outcome', 'acceptance_criteria'] as $field) {
                $updated[$field] = self::issueBriefText($input, $field, $updated[$field]);
            }
            if (array_key_exists('type', $input)) {
                $updated['type'] = self::issueType($input['type']);
            }
            if (array_key_exists('assignee_id', $input)) {
                $updated['assignee_id'] = self::assigneeId($input['assignee_id']);
                $this->requireProjectMemberAssignee($user->workspaceId, $issue['project_id'], $updated['assignee_id']);
            }
            if (array_key_exists('priority', $input)) {
                $updated['priority'] = self::issuePriority($input['priority']);
            }
            if (array_key_exists('due_date', $input)) {
                $updated['due_date'] = self::issueDueDate($input['due_date']);
            }
            if (array_key_exists('status', $input)) {
                if (!is_string($input['status']) || !in_array($input['status'], ['backlog', 'todo', 'doing', 'testing', 'done', 'cancelled'], true)) {
                    throw new ApiException(422, 'validation_failed', 'Issue status must be backlog, todo, doing, testing, done, or cancelled.');
                }
                $updated['status'] = $input['status'];
            }
            if (array_key_exists('is_shared', $input)) {
                if (!is_bool($input['is_shared'])) throw new ApiException(422, 'validation_failed', 'is_shared must be a boolean.');
                $updated['is_shared'] = $input['is_shared'];
            }
            if (array_key_exists('is_ongoing', $input)) {
                if (!is_bool($input['is_ongoing'])) throw new ApiException(422, 'validation_failed', 'is_ongoing must be a boolean.');
                $updated['is_ongoing'] = $input['is_ongoing'];
            }
            if (array_key_exists('is_blocked', $input)) {
                if (!is_bool($input['is_blocked'])) throw new ApiException(422, 'validation_failed', 'is_blocked must be a boolean.');
                if ($input['is_blocked'] && !$issue['is_blocked']) {
                    $updated['blocked_at'] = gmdate('Y-m-d H:i:s');
                    $updated['blocking_reason'] = null;
                } elseif (!$input['is_blocked']) {
                    $updated['blocked_at'] = null;
                    $updated['blocking_reason'] = null;
                }
                $updated['is_blocked'] = $input['is_blocked'];
            }
            if (array_key_exists('blocking_reason', $input)) {
                if ($input['blocking_reason'] !== null && !is_string($input['blocking_reason'])) {
                    throw new ApiException(422, 'validation_failed', 'blocking_reason must be text or null.');
                }
                $reason = trim((string) ($input['blocking_reason'] ?? ''));
                if (mb_strlen($reason, 'UTF-8') > 500) {
                    throw new ApiException(422, 'validation_failed', 'blocking_reason cannot exceed 500 characters.');
                }
                if (!$updated['is_blocked'] && $reason !== '') {
                    throw new ApiException(422, 'validation_failed', 'A blocking reason requires the issue to be blocked.');
                }
                $updated['blocking_reason'] = $reason === '' ? null : $reason;
            }
            if (array_key_exists('milestone_id', $input)) {
                if ($input['milestone_id'] !== null && (!is_int($input['milestone_id']) || $input['milestone_id'] < 1)) {
                    throw new ApiException(422, 'validation_failed', 'milestone_id must be a positive integer or null.');
                }
                $updated['milestone_id'] = $input['milestone_id'];
                if ($updated['milestone_id'] !== null
                    && $this->milestones->find($user->workspaceId, $issue['project_id'], $updated['milestone_id']) === null) {
                    throw new ApiException(422, 'validation_failed', 'Milestones must belong to the issue project.');
                }
                if ($updated['milestone_id'] !== $issue['milestone_id']) {
                    $updated['sort_order'] = $this->issues->maxSortOrder(
                        $user->workspaceId,
                        $issue['project_id'],
                        $updated['milestone_id'],
                    ) + 1;
                }
            }
            if (array_key_exists('approval_requested', $input)) {
                if (!is_bool($input['approval_requested'])) throw new ApiException(422, 'validation_failed', 'approval_requested must be a boolean.');
                if ($input['approval_requested']) {
                    if ($issue['approval_requested_at'] === null) $updated['approval_requested_at'] = gmdate('Y-m-d H:i:s');
                } else {
                    $updated['approval_requested_at'] = null;
                    $updated['approved_by'] = null;
                    $updated['approved_at'] = null;
                }
            }

            if ($updated['is_ongoing'] && $updated['status'] === 'done') {
                throw new ApiException(422, 'validation_failed', 'Ongoing issues cannot be marked done. Remove the ongoing classification first.');
            }
            if ($updated['is_ongoing'] && $updated['milestone_id'] !== null) {
                if (array_key_exists('milestone_id', $input) && $input['milestone_id'] !== null) {
                    throw new ApiException(422, 'validation_failed', 'Ongoing issues cannot belong to a milestone.');
                }
                $updated['milestone_id'] = null;
                $updated['sort_order'] = $this->issues->maxSortOrder($user->workspaceId, $issue['project_id'], null) + 1;
            }

            $assigneeChanged = $updated['assignee_id'] !== $issue['assignee_id'];
            $statusChanged = $updated['status'] !== $issue['status'];
            if (!$this->issues->update($user->workspaceId, $issueId, $updated)) {
                throw new ApiException(404, 'not_found', 'The issue was not found.');
            }
            if ($statusChanged) {
                $this->issues->recordStatusTransition($user->workspaceId, $issueId, $user->id, $issue['status'], $updated['status']);
            }
            if ($assigneeChanged) {
                $this->inboxEvents->recordAssigned($user->workspaceId, $issue['project_id'], $user->id, $updated['assignee_id'], $issueId, $updated['title']);
            }
            if ($statusChanged) {
                $this->inboxEvents->recordStatus(
                    $user->workspaceId,
                    $issue['project_id'],
                    $user->id,
                    [$updated['assignee_id'], $issue['created_by']],
                    $issueId,
                    $updated['title'],
                    $updated['status'],
                );
            }
            if ($ownsTransaction) $this->pdo->commit();
            return $this->issues->find($user->workspaceId, $issueId) ?? [];
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @param array<string, mixed> $input */
    public function moveUnassignedToMilestone(AuthenticatedUser $user, int $projectId, array $input): int
    {
        $this->requireProjectAccess($user, $projectId, 'issues.share');
        $issueIds = $input['issue_ids'] ?? null;
        if (!is_array($issueIds) || $issueIds === [] || count($issueIds) > 500) {
            throw new ApiException(422, 'validation_failed', 'Select between 1 and 500 issues to move.');
        }
        $seen = [];
        foreach ($issueIds as $issueId) {
            if (!is_int($issueId) || $issueId < 1) {
                throw new ApiException(422, 'validation_failed', 'issue_ids must contain positive integers.');
            }
            if (isset($seen[$issueId])) {
                throw new ApiException(422, 'validation_failed', 'issue_ids cannot contain duplicates.');
            }
            $seen[$issueId] = true;
        }
        /** @var non-empty-array<array-key, int<1, max>> $issueIds */

        $milestoneId = $input['milestone_id'] ?? null;
        if (!is_int($milestoneId) || $milestoneId < 1) {
            throw new ApiException(422, 'validation_failed', 'milestone_id must be a positive integer.');
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $milestone = $this->milestones->findForUpdate($user->workspaceId, $projectId, $milestoneId);
            if ($milestone === null) throw new ApiException(404, 'not_found', 'The milestone was not found.');
            if ($milestone['archived_at'] !== null) {
                throw new ApiException(422, 'validation_failed', 'Issues can only be moved to an active milestone.');
            }

            $issues = $this->issues->findManyForProjectForUpdate($user->workspaceId, $projectId, $issueIds);
            if (count($issues) !== count($issueIds)) {
                throw new ApiException(404, 'not_found', 'One or more issues were not found in this project.');
            }
            foreach ($issues as $issue) {
                if ($issue['milestone_id'] !== null) {
                    throw new ApiException(409, 'issue_already_planned', 'One or more selected issues already belong to a milestone. Refresh and try again.');
                }
                if ($issue['is_ongoing']) {
                    throw new ApiException(409, 'issue_ongoing', 'Ongoing issues cannot be moved into a milestone. Remove the ongoing classification first.');
                }
            }

            $sortOrder = $this->issues->maxSortOrder($user->workspaceId, $projectId, $milestoneId) + 1;
            $movedCount = $this->issues->moveUnassignedToMilestoneBatch(
                $user->workspaceId,
                $projectId,
                $issueIds,
                $milestoneId,
                $sortOrder,
            );
            if ($movedCount !== count($issueIds)) {
                throw new ApiException(409, 'issue_already_planned', 'One or more selected issues changed. Refresh and try again.');
            }
            if ($ownsTransaction) $this->pdo->commit();
            return $movedCount;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @param array<string, mixed> $input */
    public function bulkAssign(AuthenticatedUser $user, int $projectId, array $input): int
    {
        $this->requireProjectAccess($user, $projectId, 'issues.update');
        $issueIds = $input['issue_ids'] ?? null;
        if (!is_array($issueIds) || $issueIds === [] || count($issueIds) > 500) {
            throw new ApiException(422, 'validation_failed', 'Select between 1 and 500 issues to assign.');
        }
        $seen = [];
        foreach ($issueIds as $issueId) {
            if (!is_int($issueId) || $issueId < 1) {
                throw new ApiException(422, 'validation_failed', 'issue_ids must contain positive integers.');
            }
            if (isset($seen[$issueId])) {
                throw new ApiException(422, 'validation_failed', 'issue_ids cannot contain duplicates.');
            }
            $seen[$issueId] = true;
        }
        /** @var non-empty-array<array-key, int<1, max>> $issueIds */
        if (!array_key_exists('assignee_id', $input)) {
            throw new ApiException(422, 'validation_failed', 'assignee_id must be a project member or null.');
        }
        $assigneeId = self::assigneeId($input['assignee_id']);
        $this->requireProjectMemberAssignee($user->workspaceId, $projectId, $assigneeId);

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $issues = $this->issues->findManyForProjectForUpdate($user->workspaceId, $projectId, $issueIds);
            if (count($issues) !== count($issueIds)) {
                throw new ApiException(404, 'not_found', 'One or more issues were not found in this project.');
            }
            $changedIssues = array_values(array_filter(
                $issues,
                static fn (array $issue): bool => $issue['assignee_id'] !== $assigneeId,
            ));
            $changedIssueIds = array_column($changedIssues, 'id');
            $updatedCount = $this->issues->bulkAssignToMember(
                $user->workspaceId,
                $projectId,
                $changedIssueIds,
                $assigneeId,
            );
            if ($updatedCount !== count($changedIssues)) {
                throw new ApiException(409, 'issue_changed', 'One or more selected issues changed. Refresh and try again.');
            }
            $this->inboxEvents->recordAssignedBatch(
                $user->workspaceId,
                $projectId,
                $user->id,
                $assigneeId,
                $changedIssues,
            );
            if ($ownsTransaction) $this->pdo->commit();
            return count($issues);
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @param array<string, mixed> $input */
    public function bulkSetShared(AuthenticatedUser $user, int $projectId, array $input): int
    {
        $this->requireProjectAccess($user, $projectId, 'issues.share');
        $issueIds = $input['issue_ids'] ?? null;
        if (!is_array($issueIds) || $issueIds === [] || count($issueIds) > 500) {
            throw new ApiException(422, 'validation_failed', 'Select between 1 and 500 issues to update sharing on.');
        }
        $seen = [];
        foreach ($issueIds as $issueId) {
            if (!is_int($issueId) || $issueId < 1) {
                throw new ApiException(422, 'validation_failed', 'issue_ids must contain positive integers.');
            }
            if (isset($seen[$issueId])) {
                throw new ApiException(422, 'validation_failed', 'issue_ids cannot contain duplicates.');
            }
            $seen[$issueId] = true;
        }
        /** @var non-empty-array<array-key, int<1, max>> $issueIds */
        $isShared = $input['is_shared'] ?? null;
        if (!is_bool($isShared)) {
            throw new ApiException(422, 'validation_failed', 'is_shared must be a boolean.');
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $issues = $this->issues->findManyForProjectForUpdate($user->workspaceId, $projectId, $issueIds);
            if (count($issues) !== count($issueIds)) {
                throw new ApiException(404, 'not_found', 'One or more issues were not found in this project.');
            }
            $changedIssueIds = array_column(array_values(array_filter(
                $issues,
                static fn (array $issue): bool => $issue['is_shared'] !== $isShared,
            )), 'id');
            $updatedCount = $this->issues->bulkSetShared(
                $user->workspaceId,
                $projectId,
                $changedIssueIds,
                $isShared,
            );
            if ($updatedCount !== count($changedIssueIds)) {
                throw new ApiException(409, 'issue_changed', 'One or more selected issues changed. Refresh and try again.');
            }
            if ($ownsTransaction) $this->pdo->commit();
            return $updatedCount;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function approve(AuthenticatedUser $user, int $issueId): void
    {
        $issue = $this->issues->approvalIssue($user->workspaceId, $issueId);
        if ($issue === null) throw new ApiException(404, 'not_found', 'The approval was not found.');
        $isMember = $this->projects->isMember($user->workspaceId, $issue['project_id'], $user->id);
        if (!$isMember) throw new ApiException(404, 'not_found', 'The approval was not found.');
        if (!Permissions::can($user, 'approvals.approve', ['is_member' => $isMember])) {
            throw new ApiException(403, 'forbidden', 'You cannot approve this issue.');
        }
        $project = $this->projects->find($user->workspaceId, $issue['project_id']);
        if ($project === null) throw new ApiException(404, 'not_found', 'The project was not found.');
        ProjectLifecycle::requireWritable($project['status']);
        if (!$issue['is_shared'] || $issue['is_ongoing'] || $issue['approval_requested_at'] === null || $issue['status'] === 'cancelled') {
            throw new ApiException(404, 'not_found', 'The approval was not found.');
        }
        if ($issue['approved_at'] !== null) throw new ApiException(409, 'already_approved', 'This issue has already been approved.');

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            if (!$this->issues->approve($user->workspaceId, $issueId, $user->id)) {
                $current = $this->issues->approvalIssue($user->workspaceId, $issueId);
                if ($current !== null && $current['is_shared'] && $current['approval_requested_at'] !== null
                    && !$current['is_ongoing'] && $current['status'] !== 'cancelled' && $current['approved_at'] !== null) {
                    throw new ApiException(409, 'already_approved', 'This issue has already been approved.');
                }
                throw new ApiException(404, 'not_found', 'The approval was not found.');
            }
            $this->inboxEvents->recordApproval(
                $user->workspaceId,
                $issue['project_id'],
                $user->id,
                $issue['created_by'],
                $issueId,
                $issue['title'],
            );
            if ($ownsTransaction) $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, bool|int|string|null>
     */
    public function move(AuthenticatedUser $user, int $issueId, array $input): array
    {
        $issue = $this->issues->find($user->workspaceId, $issueId);
        if ($issue === null) throw new ApiException(404, 'not_found', 'The issue was not found.');
        $this->requireProjectAccess($user, $issue['project_id'], 'issues.update');

        $direction = $input['direction'] ?? null;
        if (array_diff(array_keys($input), ['direction']) !== [] || !is_string($direction)
            || !in_array($direction, ['up', 'down'], true)) {
            throw new ApiException(422, 'validation_failed', 'direction must be up or down.');
        }
        if (!in_array($issue['status'], ['backlog', 'todo', 'doing', 'testing'], true)) {
            throw new ApiException(422, 'validation_failed', 'Only open issues can be reordered.');
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $project = $this->projects->find($user->workspaceId, $issue['project_id'], true);
            if ($project === null) throw new ApiException(404, 'not_found', 'The project was not found.');
            ProjectLifecycle::requireWritable($project['status']);
            $this->issues->moveWithinMilestone(
                $user->workspaceId,
                $issue['project_id'],
                $issue['milestone_id'],
                $issueId,
                $direction,
                $issue['is_ongoing'],
            );
            if ($ownsTransaction) $this->pdo->commit();
            return $this->issues->find($user->workspaceId, $issueId) ?? [];
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function delete(AuthenticatedUser $user, int $issueId): void
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $issue = $this->issues->find($user->workspaceId, $issueId, true);
            if ($issue === null) {
                throw new ApiException(404, 'not_found', 'The issue was not found.');
            }
            $this->requireProjectAccess($user, $issue['project_id'], 'issues.update');
            if (!$this->issues->delete($user->workspaceId, $issueId)) {
                throw new ApiException(404, 'not_found', 'The issue was not found.');
            }
            $this->inboxEvents->removeForIssue($user->workspaceId, $issueId);
            if ($ownsTransaction) $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function unassignRemovedMember(AuthenticatedUser $user, int $projectId, int $userId): void
    {
        if (!Permissions::can($user, 'projects.manage_members')) {
            throw new ApiException(403, 'forbidden', 'You cannot manage project members.');
        }
        $this->requireProjectAccess($user, $projectId, 'issues.update', false);
        $this->issues->unassignMember($user->workspaceId, $projectId, $userId);
    }

    private function requireProjectMemberAssignee(int $workspaceId, int $projectId, ?int $assigneeId): void
    {
        if ($assigneeId !== null && !$this->projects->isMember($workspaceId, $projectId, $assigneeId)) {
            throw new ApiException(422, 'validation_failed', 'Issue assignees must be members of the project.');
        }
    }

    private static function issueType(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::ISSUE_TYPES, true)) {
            throw new ApiException(422, 'validation_failed', 'Issue type must be task, bug, feature, research, or maintenance.');
        }
        return $value;
    }

    private static function issuePriority(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::ISSUE_PRIORITIES, true)) {
            throw new ApiException(422, 'validation_failed', 'Issue priority must be low, medium, high, or urgent.');
        }
        return $value;
    }

    private static function issueDueDate(mixed $value): ?string
    {
        if ($value === null) return null;
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $matches)
            || (int) $matches[1] < 1000
            || !checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            throw new ApiException(422, 'validation_failed', 'Issue due date must be a valid YYYY-MM-DD date or null.');
        }
        return $value;
    }

    /** @param array<string, mixed> $input */
    private static function issueBriefText(array $input, string $field, string $current = ''): string
    {
        if (!array_key_exists($field, $input)) return $current;
        if (!is_string($input[$field])) {
            throw new ApiException(422, 'validation_failed', "Issue {$field} must be text.");
        }
        $value = trim($input[$field]);
        if (mb_strlen($value, 'UTF-8') > 10_000) {
            throw new ApiException(422, 'validation_failed', "Issue {$field} cannot exceed 10000 characters.");
        }
        return $value;
    }

    private static function assigneeId(mixed $value): ?int
    {
        if ($value === null) return null;
        if (!is_int($value) || $value < 1) {
            throw new ApiException(422, 'validation_failed', 'Issue assignee must be a project member or null.');
        }
        return $value;
    }

    private function requireProjectAccess(
        AuthenticatedUser $user,
        int $projectId,
        string $action,
        bool $requireWritable = true,
    ): void
    {
        $project = $this->projects->find($user->workspaceId, $projectId);
        $isMember = $project !== null && $this->projects->isMember($user->workspaceId, $projectId, $user->id);
        if ($project === null || !Permissions::can($user, $action, ['is_member' => $isMember])) {
            throw new ApiException(404, 'not_found', 'The project was not found.');
        }
        if ($requireWritable && in_array($action, ['issues.create', 'issues.update', 'issues.share'], true)) {
            ProjectLifecycle::requireWritable($project['status']);
        }
    }
}
