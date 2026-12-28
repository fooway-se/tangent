<?php

declare(strict_types=1);

namespace Tangent\Modules\Issues;

final readonly class NewIssue
{
    public function __construct(
        public int $workspaceId,
        public int $projectId,
        public string $title,
        public string $description,
        public int $creatorId,
        public ?int $sourceChannelId = null,
        public ?int $sourceMessageId = null,
        public string $type = 'task',
        public ?int $assigneeId = null,
        public ?int $milestoneId = null,
        public bool $isShared = false,
        public bool $isOngoing = false,
        public bool $approvalRequested = false,
        public string $priority = 'medium',
        public ?string $dueDate = null,
        public string $context = '',
        public string $expectedOutcome = '',
        public string $acceptanceCriteria = '',
    ) {
    }
}
