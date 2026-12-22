<?php

declare(strict_types=1);

namespace Tangent\Modules\EmailNotifications;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Tangent\Core\Mailer;
use Tangent\Modules\Chat\ChatService;
use Tangent\Modules\Issues\IssuesService;
use Tangent\Modules\Projects\RoadmapService;
use Tangent\Modules\Workspaces\WorkspaceService;

/**
 * @phpstan-import-type EmailSettings from EmailNotificationRepository
 * @phpstan-import-type NotificationMilestone from RoadmapService
 * @phpstan-type SummaryConversationItem array{type: 'conversation', project_id: int, id: int, waiting_since: string}
 * @phpstan-type SummaryIssueItem array{type: 'issue', project_id: int, id: int, title: string, blocking_reason: string|null, waiting_since: string}
 * @phpstan-type SummaryMilestoneItem array{type: 'milestone', project_id: int, id: int, title: string, notification_status: string, due_date: string, remaining_tasks: int, committed_remaining_tasks: int, committed_assigned_team_members: int, committed_tasks_without_team_assignee: int}
 * @phpstan-type SummaryItem SummaryConversationItem|SummaryIssueItem|SummaryMilestoneItem
 * @phpstan-type ProjectSummaries array<int, array{project_name: string, items: non-empty-list<SummaryItem>}>
 */
final class EmailNotificationRunner
{
    private const LOCK_NAME = 'tangent_email_notification_summary_runner';
    private const CONVERSATION_THRESHOLD_HOURS = 24;
    private const BLOCKED_THRESHOLD_HOURS = 72;

    public function __construct(
        private readonly PDO $pdo,
        private readonly EmailNotificationRepository $notifications,
        private readonly WorkspaceService $workspaces,
        private readonly ChatService $chat,
        private readonly IssuesService $issues,
        private readonly RoadmapService $roadmap,
        private readonly Mailer $mailer,
        private readonly string $publicAppUrl,
    ) {
    }

    /** @return array{sent: int, empty: int, failed: int, skipped: bool} */
    public function run(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
        $lock->execute(['lock_name' => self::LOCK_NAME]);
        if ((int) $lock->fetchColumn() !== 1) {
            return ['sent' => 0, 'empty' => 0, 'failed' => 0, 'skipped' => true];
        }

        $result = ['sent' => 0, 'empty' => 0, 'failed' => 0, 'skipped' => false];
        try {
            foreach ($this->workspaces->ids() as $workspaceId) {
                $admins = $this->workspaces->activeAdmins($workspaceId);
                $dueAdmins = [];
                foreach ($admins as $admin) {
                    $settings = $this->notifications->findSettings($workspaceId, (int) $admin['id']);
                    if ($settings === null || !$settings['enabled'] || $settings['next_send_at'] === null) continue;
                    $slot = new DateTimeImmutable($settings['next_send_at'], new DateTimeZone('UTC'));
                    if ($slot > $now) continue;
                    $dueAdmins[] = ['admin' => $admin, 'settings' => $settings, 'slot' => $slot];
                }
                if ($dueAdmins === []) continue;

                $conversations = $this->chat->unansweredCustomerConversations(
                    $workspaceId,
                    $now->modify('-' . self::CONVERSATION_THRESHOLD_HOURS . ' hours'),
                );
                $blockedIssues = $this->issues->blockedIssuesForNotifications(
                    $workspaceId,
                    $now->modify('-' . self::BLOCKED_THRESHOLD_HOURS . ' hours'),
                );
                foreach ($dueAdmins as $due) {
                    $admin = $due['admin'];
                    $settings = $due['settings'];
                    $slot = $due['slot'];
                    $slotString = EmailNotificationSchedule::utcString($slot);
                    if ($this->notifications->hasDelivery($workspaceId, (int) $admin['id'], $slotString)) {
                        $this->advance($workspaceId, (int) $admin['id'], $settings, $slotString, $now);
                        continue;
                    }

                    $milestones = $this->roadmap->milestonesForNotifications(
                        $workspaceId,
                        $settings['time_zone'],
                        $now,
                    );
                    $items = $this->combineItems($conversations, $blockedIssues, $milestones);
                    if ($items === []) {
                        $result['empty']++;
                        $this->advance($workspaceId, (int) $admin['id'], $settings, $slotString, $now);
                        continue;
                    }

                    $subject = self::safeSubject((string) $this->workspaces->name($workspaceId) . ' notification summary');
                    $body = $this->renderBody($workspaceId, $items, $now);
                    if (!$this->mailer->send((string) $admin['email'], $subject, $body)) {
                        $result['failed']++;
                        continue;
                    }

                    $recorded = $this->notifications->recordDelivery(
                        $workspaceId,
                        (int) $admin['id'],
                        $slotString,
                        EmailNotificationSchedule::utcString($now),
                    );
                    if ($recorded) $result['sent']++;
                    $this->advance($workspaceId, (int) $admin['id'], $settings, $slotString, $now);
                }
            }
            return $result;
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => self::LOCK_NAME]);
        }
    }

    /** @param EmailSettings $settings */
    private function advance(int $workspaceId, int $userId, array $settings, string $currentSlot, DateTimeImmutable $now): void
    {
        $nextSlot = EmailNotificationSchedule::nextSlot(
            $settings['frequency'],
            $settings['time_zone'],
            $settings['schedule_anchor_date'],
            $now,
        );
        $this->notifications->advanceSchedule(
            $workspaceId,
            $userId,
            $currentSlot,
            EmailNotificationSchedule::utcString($nextSlot),
        );
    }

    /**
     * @param list<array{project_id: int, project_name: string, root_message_id: int, waiting_since: string}> $conversations
     * @param list<array{id: int, project_id: int, project_name: string, title: string, blocked_at: string, blocking_reason: string|null}> $blockedIssues
     * @param list<NotificationMilestone> $milestones
     * @return ProjectSummaries
     */
    private function combineItems(array $conversations, array $blockedIssues, array $milestones): array
    {
        $items = [];
        foreach ($conversations as $conversation) {
            $projectId = (int) $conversation['project_id'];
            $items[$projectId]['project_name'] = (string) $conversation['project_name'];
            $items[$projectId]['items'][] = [
                'type' => 'conversation',
                'project_id' => $projectId,
                'id' => (int) $conversation['root_message_id'],
                'waiting_since' => (string) $conversation['waiting_since'],
            ];
        }
        foreach ($blockedIssues as $issue) {
            $projectId = (int) $issue['project_id'];
            $items[$projectId]['project_name'] = (string) $issue['project_name'];
            $items[$projectId]['items'][] = [
                'type' => 'issue',
                'project_id' => $projectId,
                'id' => (int) $issue['id'],
                'title' => (string) $issue['title'],
                'blocking_reason' => $issue['blocking_reason'] === null ? null : (string) $issue['blocking_reason'],
                'waiting_since' => (string) $issue['blocked_at'],
            ];
        }
        foreach ($milestones as $milestone) {
            $projectId = (int) $milestone['project_id'];
            $items[$projectId]['project_name'] = (string) $milestone['project_name'];
            $items[$projectId]['items'][] = [
                'type' => 'milestone',
                'project_id' => $projectId,
                'id' => (int) $milestone['id'],
                'title' => (string) $milestone['name'],
                'notification_status' => (string) $milestone['notification_status'],
                'due_date' => (string) $milestone['due_date'],
                'remaining_tasks' => (int) $milestone['remaining_tasks'],
                'committed_remaining_tasks' => (int) $milestone['committed_remaining_tasks'],
                'committed_assigned_team_members' => (int) $milestone['committed_assigned_team_members'],
                'committed_tasks_without_team_assignee' => (int) $milestone['committed_tasks_without_team_assignee'],
            ];
        }
        uasort($items, static fn (array $left, array $right): int => strcasecmp($left['project_name'], $right['project_name']));
        return $items;
    }

    /** @param ProjectSummaries $projects */
    private function renderBody(int $workspaceId, array $projects, DateTimeImmutable $now): string
    {
        $lines = [
            'Here is your Tangent notification summary. These items may need attention.',
            '',
        ];
        foreach ($projects as $project) {
            $lines[] = $project['project_name'];
            foreach ($project['items'] as $item) {
                if ($item['type'] === 'conversation') {
                    $waiting = self::formatAge($item['waiting_since'], $now);
                    $url = self::queryUrl($this->publicAppUrl . '/app.html', [
                        'workspace_id' => $workspaceId,
                        'project_id' => $item['project_id'],
                        'conversation_id' => $item['id'],
                    ]);
                    $lines[] = '- Unanswered customer conversation: ' . $url . ' (waiting ' . $waiting . ')';
                    continue;
                }
                if ($item['type'] === 'milestone') {
                    $url = self::queryUrl($this->publicAppUrl . '/app.html', [
                        'workspace_id' => $workspaceId,
                        'project_id' => $item['project_id'],
                    ]);
                    if ($item['notification_status'] === 'missed-deadline') {
                        $lines[] = '- Missed deadline: ' . $item['title'] . ': ' . $url
                            . ' (due ' . $item['due_date'] . '; ' . $item['remaining_tasks'] . ' tasks remaining)';
                    } else {
                        $lines[] = '- Needs attention: ' . $item['title'] . ': ' . $url
                            . ' (due ' . $item['due_date'] . '; ' . $item['committed_remaining_tasks']
                            . ' committed tasks across ' . $item['committed_assigned_team_members']
                            . ' team members, ' . $item['committed_tasks_without_team_assignee'] . ' without a team assignment)';
                    }
                    continue;
                }
                $waiting = self::formatAge($item['waiting_since'], $now);
                $url = self::queryUrl($this->publicAppUrl . '/app.html', [
                    'workspace_id' => $workspaceId,
                    'project_id' => $item['project_id'],
                    'issue_id' => $item['id'],
                ]);
                $lines[] = '- ' . $item['title'] . ': ' . $url . ' (blocked for ' . $waiting . ')';
                if ($item['blocking_reason'] !== null && trim($item['blocking_reason']) !== '') {
                    $lines[] = '  Reason: ' . self::safeLine($item['blocking_reason']);
                }
            }
            $lines[] = '';
        }
        $settingsUrl = self::queryUrl($this->publicAppUrl . '/app.html', [
            'workspace_id' => $workspaceId,
            'admin' => 'notifications',
        ]);
        $lines[] = 'Manage notification frequency or opt out: ' . $settingsUrl;
        return implode("\n", $lines);
    }

    /** @param array<string, int|string> $parameters */
    private static function queryUrl(string $base, array $parameters): string
    {
        return $base . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    private static function safeSubject(string $subject): string
    {
        $subject = preg_replace('/[\r\n]+/', ' ', $subject) ?? 'Tangent notification summary';
        return trim($subject) === '' ? 'Tangent notification summary' : trim($subject);
    }

    private static function safeLine(string $value): string
    {
        return trim((string) preg_replace('/[\r\n]+/', ' ', $value));
    }

    private static function formatAge(string $waitingSince, DateTimeImmutable $now): string
    {
        $start = new DateTimeImmutable($waitingSince, new DateTimeZone('UTC'));
        $seconds = max(0, $now->getTimestamp() - $start->getTimestamp());
        $days = intdiv($seconds, 86_400);
        $hours = intdiv($seconds % 86_400, 3_600);
        $minutes = intdiv($seconds % 3_600, 60);
        $parts = [];
        if ($days > 0) $parts[] = $days . ' ' . ($days === 1 ? 'day' : 'days');
        if ($hours > 0) $parts[] = $hours . ' ' . ($hours === 1 ? 'hour' : 'hours');
        if ($days === 0 && $minutes > 0) $parts[] = $minutes . ' ' . ($minutes === 1 ? 'minute' : 'minutes');
        return $parts === [] ? 'less than a minute' : implode(' ', $parts);
    }
}
