<?php

declare(strict_types=1);

namespace Tangent\Tests\Integration;

use Tangent\Modules\Chat\ChatRepository;
use Tangent\Tests\Support\ApiTestCase;

final class LoungeChatTest extends ApiTestCase
{
    public function testWorkspaceMembersShareOneLoungeAndPollMessages(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);

        $initial = $this->cookieRequest('GET', '/api/v1/lounge/messages', $admin['cookie']);
        self::assertSame(200, $initial->status, json_encode($initial->body));
        self::assertSame([], $initial->body['messages']);
        $etag = $initial->headers['etag'] ?? null;
        self::assertIsString($etag);

        $unchanged = $this->request(
            'GET',
            '/api/v1/lounge/messages',
            [],
            ['If-None-Match' => $etag],
            ['tangent_session' => $admin['cookie']],
        );
        self::assertSame(304, $unchanged->status);

        $sent = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/messages',
            $developer['cookie'],
            ['body' => 'Coffee after standup?'],
            $developer['csrf'],
        );
        self::assertSame(201, $sent->status, json_encode($sent->body));
        self::assertSame('Developer', $sent->body['message']['author_name']);
        self::assertFalse($sent->body['message']['is_client_visible']);

        $updated = $this->request(
            'GET',
            '/api/v1/lounge/messages',
            [],
            ['If-None-Match' => $etag],
            ['tangent_session' => $admin['cookie']],
        );
        self::assertSame(200, $updated->status, json_encode($updated->body));
        self::assertCount(1, $updated->body['messages']);
        self::assertSame('Coffee after standup?', $updated->body['messages'][0]['body']);

        $channel = $this->pdo->prepare(
            'SELECT COUNT(*) AS channel_count, MIN(project_id) AS project_id,
                    MIN(channel_type) AS channel_type, MIN(name) AS name
             FROM channels WHERE workspace_id = :workspace_id'
        );
        $channel->execute(['workspace_id' => $this->workspaceId]);
        $lounge = $channel->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(1, (int) $lounge['channel_count']);
        self::assertNull($lounge['project_id']);
        self::assertSame('standalone', $lounge['channel_type']);
        self::assertSame('Lounge', $lounge['name']);

        $this->cookieRequest('GET', '/api/v1/lounge/messages', $developer['cookie']);
        $count = $this->pdo->prepare(
            'SELECT COUNT(*) FROM channels WHERE workspace_id = :workspace_id'
        );
        $count->execute(['workspace_id' => $this->workspaceId]);
        self::assertSame(1, (int) $count->fetchColumn(), 'Opening Lounge again reuses the workspace channel.');
    }

    public function testDirectMessagesCreateOnePrivateConversationPerWorkspaceMemberPair(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);

        $emptyConversation = $this->cookieRequest(
            'GET',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages',
            $admin['cookie'],
        );
        self::assertSame(200, $emptyConversation->status, json_encode($emptyConversation->body));
        self::assertSame([], $emptyConversation->body['messages']);
        self::assertSame(0, $this->dmConversationCount(), 'Selecting a teammate does not persist an empty conversation.');
        $inboxBefore = $this->cookieRequest('GET', '/api/v1/inbox/events', $admin['cookie']);
        self::assertSame([], $inboxBefore->body['events']);

        $sent = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages',
            $admin['cookie'],
            ['body' => 'Can we talk privately?'],
            $admin['csrf'],
        );
        self::assertSame(201, $sent->status, json_encode($sent->body));
        self::assertSame('Can we talk privately?', $sent->body['message']['body']);
        self::assertSame('Admin', $sent->body['message']['author_name']);

        $developerHistory = $this->cookieRequest(
            'GET',
            '/api/v1/lounge/dms/' . $this->adminId . '/messages',
            $developer['cookie'],
        );
        self::assertSame(200, $developerHistory->status, json_encode($developerHistory->body));
        self::assertSame(['Can we talk privately?'], array_column($developerHistory->body['messages'], 'body'));

        $sentBack = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $this->adminId . '/messages',
            $developer['cookie'],
            ['body' => 'Sure.'],
            $developer['csrf'],
        );
        self::assertSame(201, $sentBack->status, json_encode($sentBack->body));

        $adminHistory = $this->cookieRequest(
            'GET',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages?since=0',
            $admin['cookie'],
        );
        self::assertSame(['Can we talk privately?', 'Sure.'], array_column($adminHistory->body['messages'], 'body'));

        $conversation = $this->pdo->prepare(
            'SELECT channels.channel_type, dm_conversations.user_one_id, dm_conversations.user_two_id,
                    COUNT(DISTINCT messages.id) AS message_count
             FROM dm_conversations
             INNER JOIN channels ON channels.workspace_id = dm_conversations.workspace_id
                                AND channels.id = dm_conversations.channel_id
             INNER JOIN messages ON messages.workspace_id = channels.workspace_id
                                AND messages.channel_id = channels.id
             WHERE dm_conversations.workspace_id = :workspace_id
               AND dm_conversations.user_one_id = :user_one_id
               AND dm_conversations.user_two_id = :user_two_id
             GROUP BY channels.channel_type, dm_conversations.user_one_id, dm_conversations.user_two_id'
        );
        $conversation->execute([
            'workspace_id' => $this->workspaceId,
            'user_one_id' => min($this->adminId, $this->developerId),
            'user_two_id' => max($this->adminId, $this->developerId),
        ]);
        $row = $conversation->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('dm', $row['channel_type']);
        self::assertSame(2, (int) $row['message_count']);

        $lounge = $this->cookieRequest('GET', '/api/v1/lounge/messages', $admin['cookie']);
        self::assertSame([], $lounge->body['messages']);
        $inboxAfter = $this->cookieRequest('GET', '/api/v1/inbox/events', $admin['cookie']);
        self::assertSame([], $inboxAfter->body['events'], 'Direct messages do not create project inbox events.');

        $adminDms = $this->cookieRequest('GET', '/api/v1/lounge/dms', $admin['cookie']);
        self::assertSame(200, $adminDms->status, json_encode($adminDms->body));
        self::assertSame([$this->developerId], array_column($adminDms->body['conversations'], 'user_id'));
        self::assertSame('Sure.', $adminDms->body['conversations'][0]['last_message']);
        self::assertSame((int) $sentBack->body['message']['id'], $adminDms->body['conversations'][0]['last_message_id']);
        $developerDms = $this->cookieRequest('GET', '/api/v1/lounge/dms', $developer['cookie']);
        self::assertSame([$this->adminId], array_column($developerDms->body['conversations'], 'user_id'));
    }

    public function testDirectMessagesAreWorkspaceScopedAndVisibleOnlyToTheirTwoParticipants(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);
        $otherUserId = $this->createInternalMember('Another developer', 'another@example.test');
        $other = $this->login('another@example.test');

        $created = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages',
            $admin['cookie'],
            ['body' => 'Only for Developer'],
            $admin['csrf'],
        );
        self::assertSame(201, $created->status, json_encode($created->body));

        $otherPair = $this->cookieRequest(
            'GET',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages',
            $other['cookie'],
        );
        self::assertSame(200, $otherPair->status, json_encode($otherPair->body));
        self::assertSame([], $otherPair->body['messages']);

        $otherSent = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages',
            $other['cookie'],
            ['body' => 'A separate conversation'],
            $other['csrf'],
        );
        self::assertSame(201, $otherSent->status, json_encode($otherSent->body));
        $otherHistory = $this->cookieRequest(
            'GET',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages?since=0',
            $other['cookie'],
        );
        self::assertSame(['A separate conversation'], array_column($otherHistory->body['messages'], 'body'));

        $adminHistory = $this->cookieRequest(
            'GET',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages?since=0',
            $admin['cookie'],
        );
        self::assertSame(['Only for Developer'], array_column($adminHistory->body['messages'], 'body'));

        $foreignWorkspaceId = $this->createMemberInAnotherWorkspace();
        $foreign = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $foreignWorkspaceId . '/messages',
            $admin['cookie'],
            ['body' => 'Cross-workspace attempt'],
            $admin['csrf'],
        );
        self::assertSame(404, $foreign->status, json_encode($foreign->body));

        self::assertNotSame($this->developerId, $otherUserId);
        self::assertSame(2, $this->dmConversationCount());
    }

    public function testGuestsCannotUseDirectMessagesAndRecipientsMustBeActiveInternalWorkspaceMembers(): void
    {
        $this->createGuest();
        $this->createInactiveDeveloper();
        $admin = $this->login($this->adminEmail);
        $guest = $this->login('lounge-guest@example.test');
        $guestId = (int) $guest['user']['id'];
        $inactiveId = $this->userIdByEmail('inactive-lounge@example.test');

        self::assertSame(403, $this->cookieRequest('GET', '/api/v1/lounge/dms', $guest['cookie'])->status);
        self::assertSame(403, $this->cookieRequest(
            'GET',
            '/api/v1/lounge/dms/' . $this->adminId . '/messages',
            $guest['cookie'],
        )->status);
        self::assertSame(403, $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $this->adminId . '/messages',
            $guest['cookie'],
            ['body' => 'Should not send'],
            $guest['csrf'],
        )->status);

        foreach ([$guestId, $inactiveId, $this->adminId, 99999999] as $recipientId) {
            $response = $this->cookieRequest(
                'POST',
                '/api/v1/lounge/dms/' . $recipientId . '/messages',
                $admin['cookie'],
                ['body' => 'This recipient is unavailable'],
                $admin['csrf'],
            );
            self::assertSame(404, $response->status, json_encode($response->body));
        }
        self::assertSame(0, $this->dmConversationCount());
    }

    public function testDirectMessageReadsSupportConditionalAndIncrementalPolling(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);
        $first = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages',
            $admin['cookie'],
            ['body' => 'First'],
            $admin['csrf'],
        );
        self::assertSame(201, $first->status, json_encode($first->body));

        $history = $this->cookieRequest(
            'GET',
            '/api/v1/lounge/dms/' . $this->adminId . '/messages',
            $developer['cookie'],
        );
        self::assertSame(200, $history->status, json_encode($history->body));
        $etag = $history->headers['etag'] ?? null;
        self::assertIsString($etag);

        $unchanged = $this->request(
            'GET',
            '/api/v1/lounge/dms/' . $this->adminId . '/messages',
            [],
            ['If-None-Match' => $etag],
            ['tangent_session' => $developer['cookie']],
        );
        self::assertSame(304, $unchanged->status);

        $second = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $this->adminId . '/messages',
            $developer['cookie'],
            ['body' => 'Second'],
            $developer['csrf'],
        );
        self::assertSame(201, $second->status, json_encode($second->body));
        $incremental = $this->request(
            'GET',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages?since=' . $first->body['message']['id'],
            [],
            [],
            ['tangent_session' => $admin['cookie']],
        );
        self::assertSame(200, $incremental->status, json_encode($incremental->body));
        self::assertSame(['Second'], array_column($incremental->body['messages'], 'body'));
    }

    public function testDirectMessagesSupportRepliesScopedToTheirConversation(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);
        $otherId = $this->createInternalMember('Another developer', 'another-dm@example.test');

        $root = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages',
            $admin['cookie'],
            ['body' => 'Can you review this?'],
            $admin['csrf'],
        );
        self::assertSame(201, $root->status, json_encode($root->body));
        $rootId = $root->body['message']['id'];
        self::assertNull($root->body['message']['parent_id']);

        $reply = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $this->adminId . '/messages',
            $developer['cookie'],
            ['body' => 'Yes, I will.', 'parent_id' => $rootId],
            $developer['csrf'],
        );
        self::assertSame(201, $reply->status, json_encode($reply->body));
        self::assertSame($rootId, $reply->body['message']['parent_id']);

        $nestedReply = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages',
            $admin['cookie'],
            ['body' => 'Thanks!', 'parent_id' => $reply->body['message']['id']],
            $admin['csrf'],
        );
        self::assertSame(201, $nestedReply->status, json_encode($nestedReply->body));
        self::assertSame($reply->body['message']['id'], $nestedReply->body['message']['parent_id']);

        $history = $this->cookieRequest(
            'GET',
            '/api/v1/lounge/dms/' . $this->developerId . '/messages?since=0',
            $admin['cookie'],
        );
        self::assertSame(200, $history->status, json_encode($history->body));
        self::assertSame([null, $rootId, $reply->body['message']['id']], array_column($history->body['messages'], 'parent_id'));
        self::assertSame(1, $history->body['messages'][0]['reply_count']);
        self::assertSame($reply->body['message']['id'], $history->body['messages'][0]['first_reply_id']);
        self::assertSame('Admin', $history->body['messages'][1]['parent_author_name']);
        self::assertSame('Can you review this?', $history->body['messages'][1]['parent_body']);

        $otherRoot = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $otherId . '/messages',
            $admin['cookie'],
            ['body' => 'A different conversation'],
            $admin['csrf'],
        );
        self::assertSame(201, $otherRoot->status, json_encode($otherRoot->body));
        $foreignParent = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $otherId . '/messages',
            $admin['cookie'],
            ['body' => 'This must not be attached elsewhere', 'parent_id' => $rootId],
            $admin['csrf'],
        );
        self::assertSame(404, $foreignParent->status, json_encode($foreignParent->body));

        $generalMessage = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/messages',
            $admin['cookie'],
            ['body' => 'General message'],
            $admin['csrf'],
        );
        self::assertSame(201, $generalMessage->status, json_encode($generalMessage->body));
        $generalParent = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/dms/' . $otherId . '/messages',
            $admin['cookie'],
            ['body' => 'Wrong channel', 'parent_id' => $generalMessage->body['message']['id']],
            $admin['csrf'],
        );
        self::assertSame(404, $generalParent->status, json_encode($generalParent->body));
    }

    public function testLoungeRepliesSupportNestedThreadsUpToTheSharedDepthLimit(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);
        $parentId = null;
        $messages = [];

        for ($depth = 1; $depth <= ChatRepository::MAX_THREAD_DEPTH; $depth++) {
            $author = $depth % 2 === 0 ? $developer : $admin;
            $input = ['body' => 'Lounge depth ' . $depth];
            if ($parentId !== null) $input['parent_id'] = $parentId;

            $sent = $this->cookieRequest(
                'POST',
                '/api/v1/lounge/messages',
                $author['cookie'],
                $input,
                $author['csrf'],
            );
            self::assertSame(201, $sent->status, json_encode($sent->body));
            $message = $sent->body['message'];
            self::assertSame($parentId, $message['parent_id']);
            $messages[] = $message;
            $parentId = $message['id'];
        }

        self::assertSame('Lounge depth 1', $messages[0]['body']);
        self::assertSame('Lounge depth 2', $messages[1]['body']);
        self::assertSame($messages[0]['id'], $messages[1]['parent_id']);
        self::assertSame($messages[1]['id'], $messages[2]['parent_id']);

        $history = $this->cookieRequest('GET', '/api/v1/lounge/messages?since=0', $admin['cookie']);
        self::assertSame(200, $history->status, json_encode($history->body));
        self::assertCount(ChatRepository::MAX_THREAD_DEPTH, $history->body['messages']);
        self::assertSame('Lounge depth 32', $history->body['messages'][31]['body']);
        self::assertSame($messages[30]['id'], $history->body['messages'][31]['parent_id']);

        $tooDeep = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/messages',
            $admin['cookie'],
            ['body' => 'Lounge depth 33', 'parent_id' => $parentId],
            $admin['csrf'],
        );
        self::assertSame(422, $tooDeep->status, json_encode($tooDeep->body));
        self::assertSame('validation_failed', $tooDeep->body['error']['code']);
    }

    public function testLoungePresenceListsActiveInternalMembersAndExpiresStaleViewers(): void
    {
        $this->createGuest();
        $this->createInactiveDeveloper();
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);

        $adminHeartbeat = $this->postLoungePresence($admin);
        self::assertSame(200, $adminHeartbeat->status, json_encode($adminHeartbeat->body));
        self::assertSame([
            ['id' => $this->adminId, 'name' => 'Admin'],
        ], $adminHeartbeat->body['members']);

        $developerHeartbeat = $this->postLoungePresence($developer);
        self::assertSame(200, $developerHeartbeat->status, json_encode($developerHeartbeat->body));
        self::assertSame([
            ['id' => $this->adminId, 'name' => 'Admin'],
            ['id' => $this->developerId, 'name' => 'Developer'],
        ], $developerHeartbeat->body['members']);

        $stalePresence = $this->pdo->prepare(
            'UPDATE lounge_presence SET last_seen_at = UTC_TIMESTAMP() - INTERVAL 2 MINUTE
             WHERE workspace_id = :workspace_id AND user_id = :user_id'
        );
        $stalePresence->execute([
            'workspace_id' => $this->workspaceId,
            'user_id' => $this->developerId,
        ]);
        $afterExpiry = $this->postLoungePresence($admin);
        self::assertSame([
            ['id' => $this->adminId, 'name' => 'Admin'],
        ], $afterExpiry->body['members']);
    }

    public function testLoungeCleanupRunsOncePerWorkspaceInterval(): void
    {
        $admin = $this->login($this->adminEmail);
        $staleDeveloper = $this->pdo->prepare(
            'INSERT INTO lounge_presence (workspace_id, user_id, last_seen_at)
             VALUES (:workspace_id, :user_id, UTC_TIMESTAMP() - INTERVAL 2 DAY)'
        );
        $staleDeveloper->execute(['workspace_id' => $this->workspaceId, 'user_id' => $this->developerId]);

        self::assertSame(200, $this->postLoungePresence($admin)->status);
        self::assertSame(0, $this->loungePresenceCount($this->developerId));

        $staleDeveloper->execute(['workspace_id' => $this->workspaceId, 'user_id' => $this->developerId]);
        $duringThrottle = $this->postLoungePresence($admin);
        self::assertSame(200, $duringThrottle->status);
        self::assertSame(1, $this->loungePresenceCount($this->developerId));
        self::assertSame([['id' => $this->adminId, 'name' => 'Admin']], $duringThrottle->body['members']);

        $advanceCleanup = $this->pdo->prepare(
            'UPDATE presence_cleanup_state SET last_cleaned_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR
             WHERE workspace_id = :workspace_id AND project_id = 0'
        );
        $advanceCleanup->execute(['workspace_id' => $this->workspaceId]);
        self::assertSame(200, $this->postLoungePresence($admin)->status);
        self::assertSame(0, $this->loungePresenceCount($this->developerId));
    }

    public function testReadOnlyLoungePresenceListsCurrentNamesWithoutMarkingTheViewerPresent(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);

        $empty = $this->getLoungePresence($developer);
        self::assertSame(200, $empty->status, json_encode($empty->body));
        self::assertSame([], $empty->body['members']);
        self::assertSame(0, $this->loungePresenceCount($this->developerId));

        $this->postLoungePresence($admin);
        $visible = $this->getLoungePresence($developer);
        self::assertSame([
            ['id' => $this->adminId, 'name' => 'Admin'],
        ], $visible->body['members']);
        self::assertSame(0, $this->loungePresenceCount($this->developerId));
    }

    public function testGuestsCannotReadOrPostInTheLounge(): void
    {
        $this->createGuest();
        $guest = $this->login('lounge-guest@example.test');

        self::assertSame(403, $this->cookieRequest('GET', '/api/v1/lounge/members', $guest['cookie'])->status);
        self::assertSame(403, $this->cookieRequest('GET', '/api/v1/lounge/messages', $guest['cookie'])->status);
        self::assertSame(403, $this->getLoungePresence($guest)->status);
        self::assertSame(403, $this->postLoungePresence($guest)->status);
        self::assertSame(403, $this->cookieRequest(
            'POST',
            '/api/v1/lounge/messages',
            $guest['cookie'],
            ['body' => 'Should not be visible'],
            $guest['csrf'],
        )->status);
    }

    public function testWorkspaceMembersCanListInternalLoungeMentionSuggestions(): void
    {
        $this->createGuest();
        $this->createInactiveDeveloper();
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);

        $adminResponse = $this->cookieRequest('GET', '/api/v1/lounge/members', $admin['cookie']);
        self::assertSame(200, $adminResponse->status, json_encode($adminResponse->body));
        self::assertSame(['Admin', 'Developer'], array_column($adminResponse->body['members'], 'name'));
        self::assertSame([$this->adminId, $this->developerId], array_column($adminResponse->body['members'], 'id'));
        self::assertSame(['id', 'name', 'email'], array_keys($adminResponse->body['members'][0]));
        $developerResponse = $this->cookieRequest('GET', '/api/v1/lounge/members', $developer['cookie']);
        self::assertSame(200, $developerResponse->status, json_encode($developerResponse->body));
        self::assertSame($adminResponse->body['members'], $developerResponse->body['members']);
    }

    public function testLoungeMessagesDoNotAppearInProjectInboxEvents(): void
    {
        $admin = $this->login($this->adminEmail);
        $before = $this->request('GET', '/api/v1/inbox/events', [], [], ['tangent_session' => $admin['cookie']]);
        self::assertSame([], $before->body['events']);

        $sent = $this->cookieRequest(
            'POST',
            '/api/v1/lounge/messages',
            $admin['cookie'],
            ['body' => '@Developer A workspace-wide note'],
            $admin['csrf'],
        );
        self::assertSame(201, $sent->status, json_encode($sent->body));
        $after = $this->request('GET', '/api/v1/inbox/events', [], [], ['tangent_session' => $admin['cookie']]);
        self::assertSame([], $after->body['events']);
    }

    private function createGuest(): void
    {
        $account = $this->pdo->prepare(
            'INSERT INTO user_accounts (email, password_hash) VALUES (:email, :password_hash)'
        );
        $account->execute([
            'email' => 'lounge-guest@example.test',
            'password_hash' => password_hash($this->password, PASSWORD_ARGON2ID),
        ]);
        $accountId = (int) $this->pdo->lastInsertId();

        $user = $this->pdo->prepare(
            'INSERT INTO users (workspace_id, account_id, name, email, role, is_active)
             VALUES (:workspace_id, :account_id, :name, :email, :role, 1)'
        );
        $user->execute([
            'workspace_id' => $this->workspaceId,
            'account_id' => $accountId,
            'name' => 'Lounge guest',
            'email' => 'lounge-guest@example.test',
            'role' => 'guest',
        ]);
    }

    private function createInactiveDeveloper(): void
    {
        $account = $this->pdo->prepare(
            'INSERT INTO user_accounts (email, password_hash) VALUES (:email, :password_hash)'
        );
        $account->execute([
            'email' => 'inactive-lounge@example.test',
            'password_hash' => password_hash($this->password, PASSWORD_ARGON2ID),
        ]);

        $user = $this->pdo->prepare(
            'INSERT INTO users (workspace_id, account_id, name, email, role, is_active)
             VALUES (:workspace_id, :account_id, :name, :email, :role, 0)'
        );
        $user->execute([
            'workspace_id' => $this->workspaceId,
            'account_id' => (int) $this->pdo->lastInsertId(),
            'name' => 'Inactive Member',
            'email' => 'inactive-lounge@example.test',
            'role' => 'developer',
        ]);
    }

    private function createInternalMember(string $name, string $email): int
    {
        $account = $this->pdo->prepare(
            'INSERT INTO user_accounts (email, password_hash) VALUES (:email, :password_hash)'
        );
        $account->execute([
            'email' => $email,
            'password_hash' => password_hash($this->password, PASSWORD_ARGON2ID),
        ]);
        $user = $this->pdo->prepare(
            'INSERT INTO users (workspace_id, account_id, name, email, role, is_active)
             VALUES (:workspace_id, :account_id, :name, :email, :role, 1)'
        );
        $user->execute([
            'workspace_id' => $this->workspaceId,
            'account_id' => (int) $this->pdo->lastInsertId(),
            'name' => $name,
            'email' => $email,
            'role' => 'developer',
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function createMemberInAnotherWorkspace(): int
    {
        $workspace = $this->pdo->prepare('INSERT INTO workspaces (name, slug) VALUES (:name, :slug)');
        $workspace->execute(['name' => 'Other workspace', 'slug' => 'other-' . bin2hex(random_bytes(4))]);
        $workspaceId = (int) $this->pdo->lastInsertId();
        $email = 'foreign-' . bin2hex(random_bytes(3)) . '@example.test';
        $account = $this->pdo->prepare(
            'INSERT INTO user_accounts (email, password_hash) VALUES (:email, :password_hash)'
        );
        $account->execute([
            'email' => $email,
            'password_hash' => password_hash($this->password, PASSWORD_ARGON2ID),
        ]);
        $user = $this->pdo->prepare(
            'INSERT INTO users (workspace_id, account_id, name, email, role, is_active)
             VALUES (:workspace_id, :account_id, :name, :email, :role, 1)'
        );
        $user->execute([
            'workspace_id' => $workspaceId,
            'account_id' => (int) $this->pdo->lastInsertId(),
            'name' => 'Foreign member',
            'email' => $email,
            'role' => 'developer',
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function userIdByEmail(string $email): int
    {
        $statement = $this->pdo->prepare(
            'SELECT id FROM users WHERE workspace_id = :workspace_id AND email = :email'
        );
        $statement->execute(['workspace_id' => $this->workspaceId, 'email' => $email]);
        return (int) $statement->fetchColumn();
    }

    private function dmConversationCount(): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM dm_conversations WHERE workspace_id = :workspace_id'
        );
        $statement->execute(['workspace_id' => $this->workspaceId]);
        return (int) $statement->fetchColumn();
    }

    private function postLoungePresence(array $user): \Tangent\Core\Response
    {
        return $this->cookieRequest(
            'POST',
            '/api/v1/lounge/presence',
            $user['cookie'],
            [],
            $user['csrf'],
        );
    }

    private function getLoungePresence(array $user): \Tangent\Core\Response
    {
        return $this->cookieRequest('GET', '/api/v1/lounge/presence', $user['cookie']);
    }

    private function loungePresenceCount(int $userId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM lounge_presence WHERE workspace_id = :workspace_id AND user_id = :user_id'
        );
        $statement->execute(['workspace_id' => $this->workspaceId, 'user_id' => $userId]);
        return (int) $statement->fetchColumn();
    }
}
