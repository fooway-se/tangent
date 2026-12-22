<?php

declare(strict_types=1);

namespace Tangent\Modules\Chat;

use Tangent\Core\ApiException;
use Tangent\Core\AuthenticatedUser;
use Tangent\Core\Permissions;
use Tangent\Modules\Inbox\InboxEvents;
use Tangent\Modules\Projects\ProjectLifecycle;
use Tangent\Modules\Projects\ProjectRepository;
use PDO;
use Throwable;

/**
 * @phpstan-type ChatFeed array{messages: list<array<string, mixed>>, etag: string, not_modified: bool}
 * @phpstan-type EventFeed array{events: list<array<string, mixed>>, etag: string, not_modified: bool}
 * @phpstan-type ThreadRoot array{id: int, is_client_visible: bool, depth: int, over_depth: bool}
 */
final class ChatService
{
    public function __construct(
        private readonly ChatRepository $chat,
        private readonly ProjectRepository $projects,
        private readonly InboxEvents $inboxEvents,
        private readonly PDO $pdo,
    ) {
    }

    public function createProjectChannel(int $workspaceId, int $projectId): void
    {
        $this->chat->createProjectChannel($workspaceId, $projectId);
    }

    /** @return ChatFeed */
    public function messages(
        AuthenticatedUser $user,
        int $projectId,
        ?int $sinceId,
        ?string $ifNoneMatch,
    ): array {
        $channelId = $this->visibleProjectChannel($user, $projectId);
        $latestId = $this->chat->latestMessageId($user->workspaceId, $channelId);
        $etag = '"chat-' . $channelId . '-' . $latestId . '"';
        $noNewMessages = $sinceId !== null && $sinceId >= $latestId;
        $notModified = $ifNoneMatch !== null
            && hash_equals($etag, trim($ifNoneMatch))
            && ($sinceId === null || $noNewMessages);
        $messages = $noNewMessages || $notModified
            ? []
            : $this->chat->listMessages($user->workspaceId, $channelId, $sinceId);

        return [
            'messages' => $messages,
            'etag' => $etag,
            'not_modified' => $notModified,
        ];
    }

    /** @return ChatFeed */
    public function loungeMessages(
        AuthenticatedUser $user,
        ?int $sinceId,
        ?string $ifNoneMatch,
    ): array {
        if (!Permissions::can($user, 'lounge.read')) {
            throw new ApiException(403, 'forbidden', 'You cannot read the Lounge.');
        }

        $channelId = $this->chat->findOrCreateLoungeChannel($user->workspaceId);
        $latestId = $this->chat->latestMessageId($user->workspaceId, $channelId);
        $etag = '"lounge-' . $channelId . '-' . $latestId . '"';
        $noNewMessages = $sinceId !== null && $sinceId >= $latestId;
        $notModified = $ifNoneMatch !== null
            && hash_equals($etag, trim($ifNoneMatch))
            && ($sinceId === null || $noNewMessages);
        $messages = $noNewMessages || $notModified
            ? []
            : $this->chat->listMessages($user->workspaceId, $channelId, $sinceId);

        return [
            'messages' => $messages,
            'etag' => $etag,
            'not_modified' => $notModified,
        ];
    }

    /** @return array{conversations: list<array<string, mixed>>} */
    public function loungeDms(AuthenticatedUser $user): array
    {
        if (!Permissions::can($user, 'lounge.read')) {
            throw new ApiException(403, 'forbidden', 'You cannot read Lounge direct messages.');
        }
        return ['conversations' => $this->chat->listLoungeDmConversations($user->workspaceId, $user->id)];
    }

    /** @return ChatFeed */
    public function loungeDmMessages(
        AuthenticatedUser $user,
        int $recipientId,
        ?int $sinceId,
        ?string $ifNoneMatch,
    ): array {
        if (!Permissions::can($user, 'lounge.read')) {
            throw new ApiException(403, 'forbidden', 'You cannot read Lounge direct messages.');
        }
        $this->loungeDmMemberOrThrow($user, $recipientId);

        $lowUserId = min($user->id, $recipientId);
        $highUserId = max($user->id, $recipientId);
        $channelId = $this->chat->findDmChannel($user->workspaceId, $user->id, $recipientId);
        $latestId = $channelId === null ? 0 : $this->chat->latestMessageId($user->workspaceId, $channelId);
        $etag = '"lounge-dm-' . $user->workspaceId . '-' . $lowUserId . '-' . $highUserId . '-' . $latestId . '"';
        $noNewMessages = $sinceId !== null && $sinceId >= $latestId;
        $notModified = $ifNoneMatch !== null
            && hash_equals($etag, trim($ifNoneMatch))
            && ($sinceId === null || $noNewMessages);
        $messages = $channelId === null || $noNewMessages || $notModified
            ? []
            : $this->chat->listMessages($user->workspaceId, $channelId, $sinceId);

        return [
            'messages' => $messages,
            'etag' => $etag,
            'not_modified' => $notModified,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function sendLoungeDmMessage(AuthenticatedUser $user, int $recipientId, array $input): array
    {
        if (!Permissions::can($user, 'lounge.send')) {
            throw new ApiException(403, 'forbidden', 'You cannot send Lounge direct messages.');
        }
        $this->loungeDmMemberOrThrow($user, $recipientId);

        $body = is_string($input['body'] ?? null) ? trim($input['body']) : '';
        if ($body === '' || mb_strlen($body, 'UTF-8') > 10_000) {
            throw new ApiException(422, 'validation_failed', 'Message must be between 1 and 10000 characters.');
        }
        $parentId = null;
        if (array_key_exists('parent_id', $input) && $input['parent_id'] !== null) {
            $parentId = self::positiveInteger($input['parent_id']);
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            if (!$this->chat->lockLoungeDmMembers($user->workspaceId, $user->id, $recipientId)) {
                throw new ApiException(404, 'not_found', 'The Lounge member was not found.');
            }
            $channelId = $this->chat->findDmChannel($user->workspaceId, $user->id, $recipientId);
            if ($channelId === null) {
                if ($parentId !== null) {
                    throw new ApiException(404, 'not_found', 'The parent message was not found.');
                }
                $channelId = $this->chat->createDmChannel($user->workspaceId);
                $this->chat->createDmConversation($user->workspaceId, $channelId, $user->id, $recipientId);
            }
            if ($parentId !== null) {
                $root = $this->threadRootOrThrow($user->workspaceId, $channelId, $parentId);
                $this->assertReplyDepthAllowed($root);
            }
            $message = $this->chat->createMessage($user->workspaceId, $channelId, $user->id, $parentId, $body);
            if ($ownsTransaction) $this->pdo->commit();
            return $message;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @return array{members: list<array{id: int, name: mixed, email: mixed}>} */
    public function loungeMembers(AuthenticatedUser $user): array
    {
        if (!Permissions::can($user, 'lounge.read')) {
            throw new ApiException(403, 'forbidden', 'You cannot read the Lounge.');
        }
        return ['members' => $this->chat->listLoungeMembers($user->workspaceId)];
    }

    /** @return array{members: list<array{id: int, name: mixed}>} */
    public function heartbeatLoungePresence(AuthenticatedUser $user): array
    {
        if (!Permissions::can($user, 'lounge.read')) {
            throw new ApiException(403, 'forbidden', 'You cannot read the Lounge.');
        }
        return ['members' => $this->chat->heartbeatLoungePresence($user->workspaceId, $user->id)];
    }

    /** @return array{members: list<array{id: int, name: mixed}>} */
    public function loungePresence(AuthenticatedUser $user): array
    {
        if (!Permissions::can($user, 'lounge.read')) {
            throw new ApiException(403, 'forbidden', 'You cannot read the Lounge.');
        }
        return ['members' => $this->chat->listActiveLoungePresence($user->workspaceId)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function sendLoungeMessage(AuthenticatedUser $user, array $input): array
    {
        if (!Permissions::can($user, 'lounge.send')) {
            throw new ApiException(403, 'forbidden', 'You cannot post in the Lounge.');
        }

        $body = is_string($input['body'] ?? null) ? trim($input['body']) : '';
        if ($body === '' || mb_strlen($body, 'UTF-8') > 10_000) {
            throw new ApiException(422, 'validation_failed', 'Message must be between 1 and 10000 characters.');
        }

        $channelId = $this->chat->findOrCreateLoungeChannel($user->workspaceId);
        $parentId = null;
        if (array_key_exists('parent_id', $input) && $input['parent_id'] !== null) {
            $parentId = self::positiveInteger($input['parent_id']);
            $root = $this->threadRootOrThrow($user->workspaceId, $channelId, $parentId);
            $this->assertReplyDepthAllowed($root);
        }

        return $this->chat->createMessage($user->workspaceId, $channelId, $user->id, $parentId, $body);
    }

    /** @return array<string, mixed> */
    public function message(AuthenticatedUser $user, int $projectId, int $messageId): array
    {
        $channelId = $this->visibleProjectChannel($user, $projectId);
        $message = $this->chat->getMessage($user->workspaceId, $channelId, $messageId);
        if ($message === null) throw new ApiException(404, 'not_found', 'The message was not found.');
        return $message;
    }

    /**
     * @return list<array{project_id: int, project_name: string, root_message_id: int, waiting_since: string}>
     */
    public function unansweredCustomerConversations(int $workspaceId, \DateTimeImmutable $cutoff): array
    {
        return $this->chat->unansweredCustomerConversations(
            $workspaceId,
            $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        );
    }

    /**
     * @return array{someone_else_viewing: bool}
     */
    public function heartbeatProjectPresence(AuthenticatedUser $user, int $projectId): array
    {
        $this->visibleProjectChannel($user, $projectId);
        return [
            'someone_else_viewing' => $this->chat->heartbeatProjectPresence(
                $user->workspaceId,
                $projectId,
                $user->id,
            ),
        ];
    }

    /** @return list<array{id: int, parent_id: int|null, author_id: int, author_name: mixed, body: mixed, created_at: mixed}> */
    public function clientConversationMessages(AuthenticatedUser $user, int $projectId): array
    {
        $channelId = $this->visibleProjectChannel($user, $projectId, 'client_view.read');
        return $this->chat->listClientConversationMessages($user->workspaceId, $channelId);
    }

    /** @return EventFeed */
    public function events(
        AuthenticatedUser $user,
        ?int $cursor,
        ?int $legacySinceId,
        ?string $ifNoneMatch,
    ): array
    {
        $projectIds = [];
        foreach ($this->projects->visibilityForUser($user->workspaceId, $user->id) as $project) {
            if (Permissions::can($user, 'chat.read', ['is_member' => $project['is_member']])) {
                $projectIds[] = $project['id'];
            }
        }

        return $this->eventFeed($user, $projectIds, $cursor, $legacySinceId, $ifNoneMatch, 'events');
    }

    /** @return EventFeed */
    public function projectEvents(
        AuthenticatedUser $user,
        int $projectId,
        ?int $cursor,
        ?int $legacySinceId,
        ?string $ifNoneMatch,
    ): array {
        $this->visibleProjectChannel($user, $projectId);
        return $this->eventFeed(
            $user,
            [$projectId],
            $cursor,
            $legacySinceId,
            $ifNoneMatch,
            'project-events-' . $projectId,
        );
    }

    /**
     * @param list<int> $projectIds
     * @return EventFeed
     */
    private function eventFeed(
        AuthenticatedUser $user,
        array $projectIds,
        ?int $cursor,
        ?int $legacySinceId,
        ?string $ifNoneMatch,
        string $etagScope,
    ): array {
        $cursor ??= $this->chat->eventCursorAtMessageId(
            $user->workspaceId,
            $projectIds,
            $legacySinceId ?? 0,
        );
        $latestCursor = $this->chat->latestEventCursor($user->workspaceId, $projectIds);
        $etag = '"' . $etagScope . '-' . $user->workspaceId . '-' . $latestCursor . '"';
        $notModified = $ifNoneMatch !== null
            && hash_equals($etag, trim($ifNoneMatch))
            && $cursor >= $latestCursor;
        $events = $notModified ? [] : $this->chat->listEvents($user->workspaceId, $projectIds, $cursor);

        return [
            'events' => $events,
            'etag' => $etag,
            'not_modified' => $notModified,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{id: int, body: string}
     */
    public function sendMessage(AuthenticatedUser $user, int $projectId, array $input): array
    {
        $channelId = $this->visibleProjectChannel($user, $projectId, 'chat.send');
        $body = is_string($input['body'] ?? null) ? trim($input['body']) : '';
        if ($body === '' || mb_strlen($body, 'UTF-8') > 10_000) {
            throw new ApiException(422, 'validation_failed', 'Message must be between 1 and 10000 characters.');
        }

        $parentId = null;
        if (array_key_exists('parent_id', $input) && $input['parent_id'] !== null) {
            $parentId = self::positiveInteger($input['parent_id']);
        }

        $threadParticipants = [];
        $clientVisible = false;
        if ($parentId !== null) {
            $root = $this->threadRootOrThrow($user->workspaceId, $channelId, $parentId);
            $this->assertReplyDepthAllowed($root);
            $threadParticipants = $this->chat->threadParticipantIds($user->workspaceId, $channelId, $root['id']);
            $clientVisible = $root['is_client_visible'];
        }
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $feedCursor = $this->chat->nextEventCursor($user->workspaceId);
            $message = $this->chat->createMessage(
                $user->workspaceId,
                $channelId,
                $user->id,
                $parentId,
                $body,
                $clientVisible,
                $feedCursor,
            );
            /** @var array{id: int, body: string} $message */
            $this->inboxEvents->recordMessage($user->workspaceId, $projectId, $user->id, $message, $threadParticipants);
            if ($ownsTransaction) $this->pdo->commit();
            return $message;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{id: int}
     */
    public function sendClientComment(AuthenticatedUser $user, int $projectId, array $input): array
    {
        $channelId = $this->visibleProjectChannel($user, $projectId, 'client_comments.create');
        $body = is_string($input['body'] ?? null) ? trim($input['body']) : '';
        if ($body === '' || mb_strlen($body, 'UTF-8') > 2000) {
            throw new ApiException(422, 'validation_failed', 'Comment must be between 1 and 2000 characters.');
        }
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            $feedCursor = $this->chat->nextEventCursor($user->workspaceId);
            $message = $this->chat->createMessage(
                $user->workspaceId,
                $channelId,
                $user->id,
                null,
                $body,
                true,
                $feedCursor,
            );
            /** @var array{id: int} $message */
            $this->inboxEvents->recordClientComment($user->workspaceId, $projectId, $user->id, (int) $message['id'], $body);
            if ($ownsTransaction) $this->pdo->commit();
            return $message;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @return array{project_id: int, channel_id: int, root_message_id: int, title: string} */
    public function issueContext(AuthenticatedUser $user, int $messageId): array
    {
        $message = $this->chat->messageContext($user->workspaceId, $messageId);
        if ($message === null || $message['project_id'] === null || $message['channel_type'] !== 'project') {
            throw new ApiException(404, 'not_found', 'The message was not found.');
        }

        $this->visibleProjectChannel($user, $message['project_id']);
        $root = $this->threadRootOrThrow($user->workspaceId, $message['channel_id'], $message['id']);
        return [
            'project_id' => $message['project_id'],
            'channel_id' => $message['channel_id'],
            'root_message_id' => $root['id'],
            'title' => $message['body'],
        ];
    }

    private function visibleProjectChannel(
        AuthenticatedUser $user,
        int $projectId,
        string $action = 'chat.read',
    ): int {
        $project = $this->projects->find($user->workspaceId, $projectId);
        $isMember = $project !== null && $this->projects->isMember($user->workspaceId, $projectId, $user->id);
        if ($project === null || !Permissions::can($user, $action, ['is_member' => $isMember])) {
            throw new ApiException(404, 'not_found', 'The project was not found.');
        }
        if (in_array($action, ['chat.send', 'client_comments.create'], true)) {
            ProjectLifecycle::requireWritable($project['status']);
        }

        $channelId = $this->chat->findProjectChannel($user->workspaceId, $projectId);
        if ($channelId === null) {
            throw new ApiException(500, 'internal_error', 'The project channel is not available.');
        }

        return $channelId;
    }

    private function loungeDmMemberOrThrow(AuthenticatedUser $user, int $recipientId): void
    {
        if ($recipientId === $user->id) {
            throw new ApiException(404, 'not_found', 'The Lounge member was not found.');
        }
        $member = $this->chat->loungeDmMember($user->workspaceId, $recipientId);
        if ($member === null) {
            throw new ApiException(404, 'not_found', 'The Lounge member was not found.');
        }
    }

    /** @return ThreadRoot */
    private function threadRootOrThrow(int $workspaceId, int $channelId, int $messageId): array
    {
        $root = $this->chat->threadRoot($workspaceId, $channelId, $messageId);
        if ($root === null) {
            throw new ApiException(404, 'not_found', 'The parent message was not found.');
        }
        if ($root['over_depth']) {
            throw new ApiException(
                422,
                'validation_failed',
                'This existing thread exceeds the supported depth of ' . ChatRepository::MAX_THREAD_DEPTH . ' messages and must be repaired.',
            );
        }
        return $root;
    }

    /** @param ThreadRoot $root */
    private function assertReplyDepthAllowed(array $root): void
    {
        if ($root['depth'] >= ChatRepository::MAX_THREAD_DEPTH) {
            throw new ApiException(
                422,
                'validation_failed',
                'Chat threads support a maximum depth of ' . ChatRepository::MAX_THREAD_DEPTH . ' messages, including the root.',
            );
        }
    }

    private static function positiveInteger(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new ApiException(422, 'validation_failed', 'Parent message ID must be a positive integer.');
        }

        $parsed = filter_var((string) $value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($parsed === false) {
            throw new ApiException(422, 'validation_failed', 'Parent message ID must be a positive integer.');
        }

        return $parsed;
    }
}
