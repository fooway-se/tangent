<?php

declare(strict_types=1);

namespace Tangent\Tests\Integration;

use Tangent\Tests\Support\ApiTestCase;

final class ProjectMoveTest extends ApiTestCase
{
    public function testMoveRequiresAnActiveAdminMembershipInBothWorkspaces(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);
        $project = $this->createProject($admin);
        $targetId = $this->createDestination($admin);
        $path = '/api/v1/projects/' . $project['id'];
        $body = ['workspace_id' => $targetId];

        self::assertSame(403, $this->cookieRequest('POST', $path . '/move', $developer['cookie'], $body, $developer['csrf'])->status);
        self::assertSame(403, $this->cookieRequest('POST', $path . '/move', $admin['cookie'], $body)->status);
        self::assertSame(422, $this->cookieRequest('POST', $path . '/move', $admin['cookie'], [
            'workspace_id' => $this->workspaceId,
        ], $admin['csrf'])->status);
        $membership = $this->pdo->prepare(
            'UPDATE users SET role = :role, is_active = :active WHERE workspace_id = :workspace_id AND email = :email'
        );
        foreach ([['developer', 1], ['guest', 1], ['admin', 0]] as [$role, $active]) {
            $membership->execute(['role' => $role, 'active' => $active, 'workspace_id' => $targetId, 'email' => $this->adminEmail]);
            self::assertSame(403, $this->cookieRequest('POST', $path . '/move', $admin['cookie'], $body, $admin['csrf'])->status);
            self::assertSame([], $this->cookieRequest('GET', $path . '/move-destinations', $admin['cookie'])->body['workspaces']);
        }
        $membership->execute(['role' => 'admin', 'active' => 1, 'workspace_id' => $targetId, 'email' => $this->adminEmail]);
        $this->pdo->prepare('UPDATE workspaces SET purge_after = UTC_TIMESTAMP() + INTERVAL 1 DAY WHERE id = :id')->execute(['id' => $targetId]);
        self::assertSame(403, $this->cookieRequest('POST', $path . '/move', $admin['cookie'], $body, $admin['csrf'])->status);
        self::assertSame(200, $this->cookieRequest('GET', $path, $admin['cookie'])->status);
    }

    public function testMoveKeepsProjectIdsContentAndMatchingMembershipsInTheDestination(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);
        $project = $this->createProject($admin);
        $targetId = $this->createDestination($admin);
        $path = '/api/v1/projects/' . $project['id'];
        $developerTargetId = $this->copyDeveloper($targetId);
        self::assertSame(200, $this->cookieRequest('PUT', $path . '/members/' . $this->developerId, $admin['cookie'], [], $admin['csrf'])->status);
        $guestEmail = 'source-guest@example.test';
        $guestId = $this->cookieRequest('POST', '/api/v1/users', $admin['cookie'], [
            'name' => 'Source guest', 'email' => $guestEmail, 'password' => $this->password, 'role' => 'guest',
        ], $admin['csrf'])->body['user']['id'];
        self::assertSame(200, $this->cookieRequest('PUT', $path . '/members/' . $guestId, $admin['cookie'], [], $admin['csrf'])->status);
        $guest = $this->login($guestEmail);
        $guestMessage = $this->cookieRequest('POST', $path . '/client-comments', $guest['cookie'], [
            'body' => 'Client history',
        ], $guest['csrf']);
        self::assertSame(201, $guestMessage->status, json_encode($guestMessage->body));

        $milestone = $this->cookieRequest('POST', $path . '/milestones', $admin['cookie'], [
            'name' => 'Release milestone',
        ], $admin['csrf'])->body['milestone'];
        $issue = $this->cookieRequest('POST', $path . '/issues', $developer['cookie'], [
            'title' => 'A retained issue', 'milestone_id' => $milestone['id'], 'assignee_id' => $this->developerId,
        ], $developer['csrf'])->body['issue'];
        self::assertSame($this->developerId, $issue['assignee_id']);
        $message = $this->cookieRequest('POST', $path . '/messages', $developer['cookie'], [
            'body' => 'Project history',
        ], $developer['csrf'])->body['message'];
        $reply = $this->cookieRequest('POST', $path . '/messages', $developer['cookie'], [
            'body' => 'Project reply', 'parent_id' => $message['id'],
        ], $developer['csrf'])->body['message'];
        $discussionPath = '/api/v1/issues/' . $issue['id'] . '/discussion';
        $comment = $this->cookieRequest('POST', $discussionPath, $developer['cookie'], [
            'body' => 'Issue discussion',
        ], $developer['csrf']);
        self::assertSame(201, $comment->status, json_encode($comment->body));
        self::assertSame(200, $this->cookieRequest('PUT', $path . '/notes', $admin['cookie'], ['notes' => 'Retained project notes'], $admin['csrf'])->status);
        $destinations = $this->cookieRequest('GET', $path . '/move-destinations', $admin['cookie']);
        self::assertSame([$targetId], array_column($destinations->body['workspaces'], 'id'));
        $moved = $this->cookieRequest('POST', $path . '/move', $admin['cookie'], ['workspace_id' => $targetId], $admin['csrf']);
        self::assertSame(200, $moved->status, json_encode($moved->body));
        self::assertSame($project['id'], $moved->body['project']['id']);
        self::assertSame($project['slug'], $moved->body['project']['slug']);
        self::assertSame($targetId, $moved->body['project']['workspace_id']);
        self::assertSame(404, $this->cookieRequest('GET', $path, $admin['cookie'])->status);
        self::assertSame(404, $this->cookieRequest('GET', $path . '/client-view', $guest['cookie'])->status);

        $session = $this->cookieRequest('POST', '/api/v1/workspaces/' . $targetId . '/switch', $admin['cookie'], [], $admin['csrf']);
        self::assertSame(200, $session->status);
        self::assertSame(1, preg_match('/^tangent_session=([a-f0-9]+);/', $session->headers['set-cookie'][0], $match));
        $cookies = ['tangent_session' => $match[1], 'tangent_workspace' => (string) $targetId];
        $detail = $this->request('GET', $path, cookies: $cookies);
        self::assertSame(200, $detail->status);
        self::assertEqualsCanonicalizing([$session->body['user']['id'], $developerTargetId], array_column($detail->body['members'], 'id'));
        $issues = $this->request('GET', $path . '/issues', cookies: $cookies)->body['issues'];
        self::assertSame([$issue['id']], array_column($issues, 'id'));
        self::assertSame($milestone['id'], $issues[0]['milestone_id']);
        self::assertSame($developerTargetId, $issues[0]['assignee_id']);
        $messages = $this->request('GET', $path . '/messages', cookies: $cookies)->body['messages'];
        self::assertContains($message['id'], array_column($messages, 'id'));
        self::assertContains($reply['id'], array_column($messages, 'id'));
        self::assertContains('Client history', array_column($messages, 'body'));
        $discussion = $this->request('GET', $discussionPath, cookies: $cookies);
        self::assertSame(200, $discussion->status);
        self::assertContains('Issue discussion', array_column($discussion->body['messages'], 'body'));
        self::assertSame('Retained project notes', $this->request('GET', $path . '/notes', cookies: $cookies)->body['notes']);
    }

    public function testMoveReportsDestinationSlugConflictAndLeavesBothProjectsInPlace(): void
    {
        $admin = $this->login($this->adminEmail);
        $project = $this->createProject($admin);
        $targetId = $this->createDestination($admin);
        $session = $this->cookieRequest('POST', '/api/v1/workspaces/' . $targetId . '/switch', $admin['cookie'], [], $admin['csrf']);
        self::assertSame(200, $session->status);
        self::assertSame(1, preg_match('/^tangent_session=([a-f0-9]+);/', $session->headers['set-cookie'][0], $match));
        $cookies = ['tangent_session' => $match[1], 'tangent_workspace' => (string) $targetId];
        $created = $this->request('POST', '/api/v1/projects', ['name' => $project['name']], [
            'X-CSRF-Token' => $session->body['csrf_token'],
        ], $cookies);
        self::assertSame(201, $created->status);

        $source = $this->login($this->adminEmail);
        $path = '/api/v1/projects/' . $project['id'];
        $response = $this->cookieRequest('POST', $path . '/move', $source['cookie'], ['workspace_id' => $targetId], $source['csrf']);
        self::assertSame(409, $response->status);
        self::assertSame('project_slug_taken', $response->body['error']['code']);
        self::assertSame($project['id'], $this->cookieRequest('GET', $path, $source['cookie'])->body['project']['id']);
        self::assertSame([$created->body['project']['id']], array_column($this->request('GET', '/api/v1/projects', cookies: $cookies)->body['projects'], 'id'));
    }

    private function createProject(array $admin): array
    {
        $response = $this->cookieRequest('POST', '/api/v1/projects', $admin['cookie'], ['name' => 'Transfer project'], $admin['csrf']);
        self::assertSame(201, $response->status);
        return $response->body['project'];
    }

    private function createDestination(array $admin): int
    {
        $response = $this->cookieRequest('POST', '/api/v1/workspaces', $admin['cookie'], ['name' => 'Destination workspace'], $admin['csrf']);
        self::assertSame(201, $response->status);
        return $response->body['workspace']['id'];
    }

    private function copyDeveloper(int $targetId): int
    {
        $this->pdo->prepare(
            'INSERT INTO users (workspace_id, account_id, name, email, role)
             SELECT :target_id, account_id, name, email, role FROM users WHERE workspace_id = :source_id AND id = :id'
        )->execute(['target_id' => $targetId, 'source_id' => $this->workspaceId, 'id' => $this->developerId]);
        return (int) $this->pdo->lastInsertId();
    }
}
