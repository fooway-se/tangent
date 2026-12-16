<?php

declare(strict_types=1);

namespace Tangent\Tests\Integration;

use Tangent\Modules\Projects\ProjectRepository;
use Tangent\Core\Response;
use Tangent\Modules\Workspaces\WorkspaceDeletion;
use Tangent\Modules\Workspaces\WorkspaceRepository;
use Tangent\Tests\Support\ApiTestCase;

final class WorkspaceDeletionTest extends ApiTestCase
{
    public function testDeletionRequiresAnotherActiveAdminWorkspaceForTheSameAccount(): void
    {
        $admin = $this->login($this->adminEmail);
        $path = '/api/v1/workspaces/' . $this->workspaceId;
        $delete = fn (): Response => $this->cookieRequest('DELETE', $path, $admin['cookie'], [
            'name' => 'Test workspace',
        ], $admin['csrf']);
        $assertBlocked = static function (Response $response): void {
            self::assertSame(409, $response->status, json_encode($response->body));
            self::assertSame('workspace_requires_another_admin_workspace', $response->body['error']['code']);
        };
        $assertBlocked($delete());

        $other = $this->cookieRequest('POST', '/api/v1/workspaces', $admin['cookie'], [
            'name' => 'Fallback workspace',
        ], $admin['csrf']);
        self::assertSame(201, $other->status);
        $otherId = $other->body['workspace']['id'];
        $this->pdo->prepare(
            "INSERT INTO users (workspace_id, account_id, name, email, role)
             SELECT :workspace_id, account_id, name, email, 'admin'
             FROM users WHERE workspace_id = :source_workspace AND id = :id"
        )->execute(['workspace_id' => $otherId, 'source_workspace' => $this->workspaceId, 'id' => $this->developerId]);
        $setMembership = $this->pdo->prepare(
            'UPDATE users SET role = :role, is_active = :is_active
             WHERE workspace_id = :workspace_id AND email = :email'
        );
        foreach ([['developer', 1], ['guest', 1], ['admin', 0]] as [$role, $isActive]) {
            $setMembership->execute([
                'workspace_id' => $otherId, 'email' => $this->adminEmail, 'role' => $role, 'is_active' => $isActive,
            ]);
            $assertBlocked($delete());
        }

        $setMembership->execute([
            'workspace_id' => $otherId, 'email' => $this->adminEmail, 'role' => 'admin', 'is_active' => 1,
        ]);
        $setDeadline = $this->pdo->prepare('UPDATE workspaces SET purge_after = :deadline WHERE id = :id');
        $setDeadline->execute(['id' => $otherId, 'deadline' => gmdate('Y-m-d H:i:s', time() + 86400)]);
        $assertBlocked($delete());
        $setDeadline->execute(['id' => $otherId, 'deadline' => null]);

        self::assertSame(200, $delete()->status);
        $fallback = $this->login($this->adminEmail);
        self::assertSame($otherId, $fallback['user']['workspace_id']);
        $assertBlocked($this->request('DELETE', '/api/v1/workspaces/' . $otherId, ['name' => 'Fallback workspace'], [
            'X-CSRF-Token' => $fallback['csrf'],
        ], ['tangent_session' => $fallback['cookie'], 'tangent_workspace' => (string) $otherId]));
    }

    public function testDeletionRequiresTheActiveWorkspaceAdminAndExactName(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);
        $path = '/api/v1/workspaces/' . $this->workspaceId;
        $confirmation = ['name' => 'Test workspace'];
        $other = $this->cookieRequest('POST', '/api/v1/workspaces', $admin['cookie'], [
            'name' => 'Other workspace',
        ], $admin['csrf'])->body['workspace'];

        self::assertSame(403, $this->cookieRequest('DELETE', $path, $developer['cookie'], $confirmation, $developer['csrf'])->status);
        self::assertSame(403, $this->cookieRequest('DELETE', $path, $admin['cookie'], $confirmation)->status);
        self::assertSame(403, $this->cookieRequest('DELETE', '/api/v1/workspaces/' . $other['id'], $admin['cookie'], [
            'name' => $other['name'],
        ], $admin['csrf'])->status);
        foreach ([[], ['name' => 'test workspace'], ['name' => 'Test workspace ']] as $body) {
            self::assertSame(422, $this->cookieRequest('DELETE', $path, $admin['cookie'], $body, $admin['csrf'])->status);
        }
        self::assertSame(200, $this->cookieRequest('GET', '/api/v1/projects', $admin['cookie'])->status);
    }

    public function testEvenAnArchivedProjectBlocksWorkspaceDeletion(): void
    {
        $admin = $this->login($this->adminEmail);
        $created = $this->cookieRequest('POST', '/api/v1/projects', $admin['cookie'], ['name' => 'Keep this project'], $admin['csrf']);
        self::assertSame(201, $created->status);
        $projectPath = '/api/v1/projects/' . $created->body['project']['id'];
        $archived = $this->cookieRequest('PATCH', $projectPath, $admin['cookie'], ['status' => 'archived'], $admin['csrf']);
        self::assertSame(200, $archived->status);
        self::assertSame('archived', $archived->body['project']['status']);

        $deletion = $this->cookieRequest('DELETE', '/api/v1/workspaces/' . $this->workspaceId, $admin['cookie'], [
            'name' => 'Test workspace',
        ], $admin['csrf']);
        self::assertSame(409, $deletion->status);
        self::assertSame('workspace_has_projects', $deletion->body['error']['code']);
        self::assertSame(200, $this->cookieRequest('GET', $projectPath, $admin['cookie'])->status);
    }

    public function testDeletedWorkspaceSuspendsAccessAndItsOnlyAdminCanSignInAndRestore(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);
        $original = $this->cookieRequest('GET', '/api/v1/workspaces', $admin['cookie'])->body['workspaces'][0];
        $token = $this->cookieRequest('POST', '/api/v1/tokens', $admin['cookie'], ['label' => 'API'], $admin['csrf'])->body['token'];
        $fallback = $this->cookieRequest('POST', '/api/v1/workspaces', $admin['cookie'], [
            'name' => 'Temporary fallback workspace',
        ], $admin['csrf']);
        self::assertSame(201, $fallback->status);
        $path = '/api/v1/workspaces/' . $this->workspaceId;

        $deleted = $this->cookieRequest('DELETE', $path, $admin['cookie'], ['name' => $original['name']], $admin['csrf']);
        self::assertSame(200, $deleted->status, json_encode($deleted->body));
        $deadline = strtotime($deleted->body['workspace']['purge_after']);
        self::assertEqualsWithDelta(time() + 7 * 86400, $deadline, 5);
        self::assertSame(401, $this->cookieRequest('GET', '/api/v1/auth/me', $developer['cookie'])->status);
        self::assertSame(401, $this->request('GET', '/api/v1/projects', headers: ['Authorization' => 'Bearer ' . $token])->status);
        self::assertSame(403, $this->cookieRequest('GET', '/api/v1/projects', $admin['cookie'])->status);
        // The account can lose its fallback after deletion was scheduled.
        $this->pdo->prepare('UPDATE users SET is_active = 0 WHERE workspace_id = :workspace_id AND email = :email')
            ->execute(['workspace_id' => $fallback->body['workspace']['id'], 'email' => $this->adminEmail]);
        self::assertSame([], $this->cookieRequest('GET', '/api/v1/workspaces', $admin['cookie'])->body['workspaces']);

        $recovery = $this->login($this->adminEmail);
        self::assertTrue($recovery['user']['workspace_pending_deletion']);
        $listed = $this->cookieRequest('GET', '/api/v1/workspaces/deleted', $recovery['cookie']);
        self::assertSame([$deleted->body['workspace']], $listed->body['workspaces']);
        $restored = $this->cookieRequest('POST', $path . '/restore', $recovery['cookie'], [], $recovery['csrf']);
        self::assertSame(200, $restored->status, json_encode($restored->body));
        self::assertSame($original, $restored->body['workspace']);
        self::assertSame(200, $this->cookieRequest('GET', '/api/v1/projects', $recovery['cookie'])->status);
    }

    public function testExpiredWorkspaceCannotBeRestoredAndPurgePreservesOtherWorkspaces(): void
    {
        $admin = $this->login($this->adminEmail);
        $other = $this->cookieRequest('POST', '/api/v1/workspaces', $admin['cookie'], [
            'name' => 'Other workspace',
        ], $admin['csrf'])->body['workspace'];
        $chat = $this->cookieRequest('POST', '/api/v1/lounge/messages', $admin['cookie'], [
            'body' => 'Remove this workspace message',
        ], $admin['csrf']);
        self::assertSame(201, $chat->status, json_encode($chat->body));
        $path = '/api/v1/workspaces/' . $this->workspaceId;
        self::assertSame(200, $this->cookieRequest('DELETE', $path, $admin['cookie'], [
            'name' => 'Test workspace',
        ], $admin['csrf'])->status);
        $deletion = new WorkspaceDeletion($this->pdo, new WorkspaceRepository($this->pdo), new ProjectRepository($this->pdo));
        self::assertSame(0, $deletion->purgeExpired());

        $this->pdo->prepare('UPDATE workspaces SET purge_after = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE id = :id')
            ->execute(['id' => $this->workspaceId]);
        $recovery = $this->login($this->adminEmail);
        self::assertSame($other['id'], $recovery['user']['workspace_id']);
        $response = $this->request('POST', $path . '/restore', headers: ['X-CSRF-Token' => $recovery['csrf']], cookies: [
            'tangent_session' => $recovery['cookie'], 'tangent_workspace' => (string) $other['id'],
        ]);
        self::assertSame(404, $response->status);
        self::assertSame(1, $deletion->purgeExpired());
        self::assertSame(0, $deletion->purgeExpired());
        self::assertSame($other['id'], $this->login($this->adminEmail)['user']['workspace_id']);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM workspaces WHERE id = :id');
        $count->execute(['id' => $this->workspaceId]);
        self::assertSame(0, (int) $count->fetchColumn());
    }

    public function testWorkspaceRecoveryIsAvailableFromAnotherWorkspaceOnlyToItsAdmins(): void
    {
        $admin = $this->login($this->adminEmail);
        $other = $this->cookieRequest('POST', '/api/v1/workspaces', $admin['cookie'], [
            'name' => 'Other workspace',
        ], $admin['csrf'])->body['workspace'];
        $path = '/api/v1/workspaces/' . $this->workspaceId;
        self::assertSame(200, $this->cookieRequest('DELETE', $path, $admin['cookie'], [
            'name' => 'Test workspace',
        ], $admin['csrf'])->status);

        $destination = $this->login($this->adminEmail);
        self::assertSame($other['id'], $destination['user']['workspace_id']);
        $cookies = ['tangent_session' => $destination['cookie'], 'tangent_workspace' => (string) $other['id']];
        $listed = $this->request('GET', '/api/v1/workspaces/deleted', cookies: $cookies);
        self::assertSame([$this->workspaceId], array_column($listed->body['workspaces'], 'id'));
        $developer = $this->request('POST', '/api/v1/users', [
            'name' => 'Other developer',
            'email' => 'other-developer@example.test',
            'password' => $this->password,
        ], ['X-CSRF-Token' => $destination['csrf']], $cookies);
        self::assertSame(201, $developer->status);
        $member = $this->login('other-developer@example.test');
        $memberCookies = ['tangent_session' => $member['cookie'], 'tangent_workspace' => (string) $other['id']];
        self::assertSame([], $this->request('GET', '/api/v1/workspaces/deleted', cookies: $memberCookies)->body['workspaces']);
        self::assertSame(404, $this->request('POST', $path . '/restore', headers: [
            'X-CSRF-Token' => $member['csrf'],
        ], cookies: $memberCookies)->status);
        self::assertSame(200, $this->request('POST', $path . '/restore', headers: [
            'X-CSRF-Token' => $destination['csrf'],
        ], cookies: $cookies)->status);
    }
}
