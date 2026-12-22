<?php

declare(strict_types=1);

namespace Tangent\Modules\Projects;

use DateTimeImmutable;
use DateTimeZone;
use Tangent\Core\ApiException;
use Tangent\Core\AuthenticatedUser;
use Tangent\Core\Permissions;

/**
 * @phpstan-import-type RoadmapMilestone from RoadmapRepository
 * @phpstan-type NotificationMilestone array{id: int, project_id: int, project_name: string, project_status: string, name: string, due_date: string|null, total_tasks: int, completed_tasks: int, remaining_tasks: int, committed_remaining_tasks: int, assigned_team_members: int, committed_assigned_team_members: int, tasks_without_team_assignee: int, committed_tasks_without_team_assignee: int, notification_status: string}
 */
final class RoadmapService
{
    private const DAYS_UNTIL_DEADLINE_NEEDS_ATTENTION = 7;

    public function __construct(private readonly RoadmapRepository $roadmap)
    {
    }

    /**
     * @return list<non-empty-array<string, int|string|null>>
     */
    public function list(AuthenticatedUser $user): array
    {
        if (!Permissions::can($user, 'roadmap.read')) {
            throw new ApiException(403, 'forbidden', 'You cannot view the team roadmap.');
        }

        return $this->roadmap->listForWorkspace(
            $user->workspaceId,
            $user->role === 'admin' ? null : $user->id,
        );
    }

    /**
     * @return list<NotificationMilestone>
     */
    public function milestonesForNotifications(
        int $workspaceId,
        string $timeZone,
        DateTimeImmutable $now,
    ): array {
        $today = $now->setTimezone(new DateTimeZone($timeZone))->format('Y-m-d');
        $items = [];
        foreach ($this->roadmap->listForWorkspace($workspaceId, null) as $milestone) {
            $status = self::notificationStatus($milestone, $today);
            if ($status === null) continue;
            $milestone['notification_status'] = $status;
            $items[] = $milestone;
        }
        return $items;
    }

    /** @param RoadmapMilestone $milestone */
    private static function notificationStatus(array $milestone, string $today): ?string
    {
        $total = (int) $milestone['total_tasks'];
        $done = (int) $milestone['completed_tasks'];
        $remaining = (int) $milestone['remaining_tasks'];
        if ($total > 0 && $remaining === 0 && $done === $total) return null;

        $dueDate = $milestone['due_date'];
        if (!is_string($dueDate)) return null;
        if ($dueDate < $today) return 'missed-deadline';

        $todayDate = new DateTimeImmutable($today, new DateTimeZone('UTC'));
        $deadline = new DateTimeImmutable($dueDate, new DateTimeZone('UTC'));
        $daysUntil = (int) $todayDate->diff($deadline)->format('%r%a');
        if ($daysUntil > self::DAYS_UNTIL_DEADLINE_NEEDS_ATTENTION) return null;

        $committedRemaining = (int) $milestone['committed_remaining_tasks'];
        $assignedTeamMembers = (int) $milestone['committed_assigned_team_members'];
        $unassignedCommittedTasks = (int) $milestone['committed_tasks_without_team_assignee'];
        $tooMuchWorkForAssignedTeam = $committedRemaining > max(2, $assignedTeamMembers * 2);
        if ($committedRemaining > 0 && ($unassignedCommittedTasks > 0 || $tooMuchWorkForAssignedTeam)) {
            return 'needs-attention';
        }
        return null;
    }
}
