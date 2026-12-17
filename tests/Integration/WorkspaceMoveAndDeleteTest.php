<?php

declare(strict_types=1);

namespace Tangent\Tests\Integration;

use Tangent\Tests\Support\ApiTestCase;

final class WorkspaceMoveAndDeleteTest extends ApiTestCase
{
    public function testRestoreMovesBackOnlyRecordedProjectsStillAvailableInTheirDestination(): void
    {
        $admin = $this->login($this->adminEmail);
        $targetId = $this->createDestination($admin);
        $project = $this->createProject($admin, 'Return this project');
        $pending = $this->createProject($admin, 'Leave this deleted project');
        $path = '/api/v1/workspaces/' . $this->workspaceId;
        self::assertSame(200, $this->cookieRequest('DELETE', $path, $admin['cookie'], [
            'name' => 'Test workspace', 'destination_workspace_id' => $targetId,
        ], $admin['csrf'])->status);
        $destination = $this->login($this->adminEmail);
        self::assertSame($targetId, $destination['user']['workspace_id']);
        $cookies = ['tangent_session' => $destination['cookie'], 'tangent_workspace' => (string) $targetId];
        $headers = ['X-CSRF-Token' => $destination['csrf']];
        $unrelated = $this->request('POST', '/api/v1/projects', ['name' => 'Destination-only project'], $headers, $cookies);
        self::assertSame(201, $unrelated->status);
        self::assertSame(200, $this->request('DELETE', '/api/v1/projects/' . $pending['id'], [
            'name' => $pending['name'],
        ], $headers, $cookies)->status);
        $listed = $this->request('GET', '/api/v1/workspaces/deleted', cookies: $cookies);
        self::assertSame(200, $listed->status);
        self::assertSame(
            ['workspace_id' => $targetId, 'workspace_name' => 'Destination workspace', 'project_count' => 1],
            $listed->body['workspaces'][0]['project_recovery'] ?? null,
        );
        $restored = $this->request('POST', $path . '/restore', ['move_projects_back' => true], $headers, $cookies);
        self::assertSame(200, $restored->status, json_encode($restored->body));
        self::assertSame(1, $restored->body['moved_project_count']);
        $source = $this->login($this->adminEmail);
        self::assertSame([$project['id']], array_column($this->cookieRequest('GET', '/api/v1/projects', $source['cookie'])->body['projects'], 'id'));
        self::assertSame([$unrelated->body['project']['id']], array_column($this->request('GET', '/api/v1/projects', cookies: $cookies)->body['projects'], 'id'));
        self::assertSame([$pending['id']], array_column($this->request('GET', '/api/v1/projects/deleted', cookies: $cookies)->body['projects'], 'id'));
        self::assertSame(404, $this->request('POST', $path . '/restore', ['move_projects_back' => true], $headers, $cookies)->status);
    }

    public function testMoveBackRequiresAnActiveAdminOfBothWorkspacesAndLeavesPlainRestoreAvailable(): void
    {
        $admin = $this->login($this->adminEmail);
        $targetId = $this->createDestination($admin);
        $this->createProject($admin, 'Keep admin scope');
        $path = '/api/v1/workspaces/' . $this->workspaceId;
        self::assertSame(200, $this->cookieRequest('DELETE', $path, $admin['cookie'], [
            'name' => 'Test workspace', 'destination_workspace_id' => $targetId,
        ], $admin['csrf'])->status);
        $destination = $this->login($this->adminEmail);
        $cookies = ['tangent_session' => $destination['cookie'], 'tangent_workspace' => (string) $targetId];
        $headers = ['X-CSRF-Token' => $destination['csrf']];
        self::assertSame(403, $this->request('POST', $path . '/restore', ['move_projects_back' => true], cookies: $cookies)->status);
        $changeRole = $this->pdo->prepare('UPDATE users SET role = :role WHERE workspace_id = :workspace_id AND email = :email');
        $changeRole->execute(['role' => 'developer', 'workspace_id' => $this->workspaceId, 'email' => $this->adminEmail]);
        self::assertSame(404, $this->request('POST', $path . '/restore', ['move_projects_back' => true], $headers, $cookies)->status);
        $changeRole->execute(['role' => 'admin', 'workspace_id' => $this->workspaceId, 'email' => $this->adminEmail]);
        $changeRole->execute(['role' => 'developer', 'workspace_id' => $targetId, 'email' => $this->adminEmail]);
        $listed = $this->request('GET', '/api/v1/workspaces/deleted', cookies: $cookies);
        self::assertArrayNotHasKey('project_recovery', $listed->body['workspaces'][0]);
        self::assertSame(403, $this->request('POST', $path . '/restore', ['move_projects_back' => true], $headers, $cookies)->status);
        self::assertCount(1, $this->request('GET', '/api/v1/workspaces/deleted', cookies: $cookies)->body['workspaces']);
        self::assertSame(200, $this->request('POST', $path . '/restore', headers: $headers, cookies: $cookies)->status);
    }

    public function testMovesProjectsAndSchedulesSevenDayRecoveryInOneRequest(): void
    {
        $admin = $this->login($this->adminEmail);
        $targetId = $this->createDestination($admin);
        $project = $this->createProject($admin, 'Project to keep');
        $archived = $this->createProject($admin, 'Archived project to keep');
        self::assertSame(200, $this->cookieRequest('PATCH', '/api/v1/projects/' . $archived['id'], $admin['cookie'], [
            'status' => 'archived',
        ], $admin['csrf'])->status);
        $path = '/api/v1/workspaces/' . $this->workspaceId;
        $deleted = $this->cookieRequest('DELETE', $path, $admin['cookie'], [
            'name' => 'Test workspace', 'destination_workspace_id' => $targetId,
        ], $admin['csrf']);
        self::assertSame(200, $deleted->status, json_encode($deleted->body));
        self::assertEqualsWithDelta(time() + 7 * 86400, strtotime($deleted->body['workspace']['purge_after']), 5);
        self::assertSame(403, $this->cookieRequest('GET', '/api/v1/projects', $admin['cookie'])->status);

        $destination = $this->login($this->adminEmail);
        self::assertSame($targetId, $destination['user']['workspace_id']);
        $cookies = ['tangent_session' => $destination['cookie'], 'tangent_workspace' => (string) $targetId];
        $projectPath = '/api/v1/projects/' . $project['id'];
        $moved = $this->request('GET', $projectPath, cookies: $cookies);
        self::assertSame($targetId, $moved->body['project']['workspace_id']);
        self::assertSame($project['id'], $moved->body['project']['id']);
        $archivedPath = '/api/v1/projects/' . $archived['id'];
        self::assertSame('archived', $this->request('GET', $archivedPath, cookies: $cookies)->body['project']['status']);

        $restored = $this->request('POST', $path . '/restore', headers: [
            'X-CSRF-Token' => $destination['csrf'],
        ], cookies: $cookies);
        self::assertSame(200, $restored->status);
        $source = $this->login($this->adminEmail);
        self::assertSame($this->workspaceId, $source['user']['workspace_id']);
        self::assertSame([], $this->cookieRequest('GET', '/api/v1/projects', $source['cookie'])->body['projects']);
        self::assertSame(200, $this->request('GET', $projectPath, cookies: $cookies)->status);
        self::assertSame(200, $this->cookieRequest('DELETE', $path, $source['cookie'], [
            'name' => 'Test workspace',
        ], $source['csrf'])->status);
        $listed = $this->request('GET', '/api/v1/workspaces/deleted', cookies: $cookies);
        self::assertArrayNotHasKey('project_recovery', $listed->body['workspaces'][0]);
        $laterRestore = $this->request('POST', $path . '/restore', ['move_projects_back' => true], [
            'X-CSRF-Token' => $destination['csrf'],
        ], $cookies);
        self::assertSame(409, $laterRestore->status);
        self::assertSame('workspace_projects_unavailable', $laterRestore->body['error']['code']);
        self::assertSame(200, $this->request('GET', $projectPath, cookies: $cookies)->status);
    }

    public function testCombinedDeleteChecksConfirmationCsrfAndBothActiveAdminMemberships(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);
        $targetId = $this->createDestination($admin);
        $project = $this->createProject($admin, 'Do not move without permission');
        $path = '/api/v1/workspaces/' . $this->workspaceId;
        $body = ['name' => 'Test workspace', 'destination_workspace_id' => $targetId];
        self::assertSame(403, $this->cookieRequest('DELETE', $path, $developer['cookie'], $body, $developer['csrf'])->status);
        self::assertSame(403, $this->cookieRequest('DELETE', $path, $admin['cookie'], $body)->status);
        self::assertSame(422, $this->cookieRequest('DELETE', $path, $admin['cookie'], [...$body, 'name' => 'Wrong name'], $admin['csrf'])->status);
        self::assertSame(422, $this->cookieRequest('DELETE', $path, $admin['cookie'], [
            ...$body, 'destination_workspace_id' => $this->workspaceId,
        ], $admin['csrf'])->status);
        $setRole = $this->pdo->prepare('UPDATE users SET role = :role, is_active = :active WHERE workspace_id = :workspace_id AND email = :email');
        foreach ([['developer', 1], ['guest', 1], ['admin', 0]] as [$role, $active]) {
            $setRole->execute(['role' => $role, 'active' => $active, 'workspace_id' => $targetId, 'email' => $this->adminEmail]);
            self::assertSame(403, $this->cookieRequest('DELETE', $path, $admin['cookie'], $body, $admin['csrf'])->status);
        }
        $setRole->execute(['role' => 'admin', 'active' => 1, 'workspace_id' => $targetId, 'email' => $this->adminEmail]);
        $this->pdo->prepare('UPDATE workspaces SET purge_after = UTC_TIMESTAMP() + INTERVAL 1 DAY WHERE id = :id')
            ->execute(['id' => $targetId]);
        self::assertSame(403, $this->cookieRequest('DELETE', $path, $admin['cookie'], $body, $admin['csrf'])->status);
        self::assertSame([$project['id']], array_column($this->cookieRequest('GET', '/api/v1/projects', $admin['cookie'])->body['projects'], 'id'));
        self::assertSame([$targetId], array_column($this->cookieRequest('GET', '/api/v1/workspaces/deleted', $admin['cookie'])->body['workspaces'], 'id'));
    }

    public function testPendingProjectDeletionBlocksTheCombinedActionBeforeMovingAnything(): void
    {
        $admin = $this->login($this->adminEmail);
        $targetId = $this->createDestination($admin);
        $kept = $this->createProject($admin, 'Keep in source');
        $pending = $this->createProject($admin, 'Awaiting purge');
        self::assertSame(200, $this->cookieRequest('DELETE', '/api/v1/projects/' . $pending['id'], $admin['cookie'], [
            'name' => $pending['name'],
        ], $admin['csrf'])->status);
        $response = $this->cookieRequest('DELETE', '/api/v1/workspaces/' . $this->workspaceId, $admin['cookie'], [
            'name' => 'Test workspace', 'destination_workspace_id' => $targetId,
        ], $admin['csrf']);
        self::assertSame(409, $response->status);
        self::assertSame('project_move_pending_deletion', $response->body['error']['code']);
        self::assertSame([$kept['id']], array_column($this->cookieRequest('GET', '/api/v1/projects', $admin['cookie'])->body['projects'], 'id'));
        self::assertSame([], $this->cookieRequest('GET', '/api/v1/workspaces/deleted', $admin['cookie'])->body['workspaces']);
    }

    public function testAConflictLeavesAllProjectsAndTheWorkspaceInPlace(): void
    {
        $admin = $this->login($this->adminEmail);
        $targetId = $this->createDestination($admin);
        $first = $this->createProject($admin, 'First project');
        $conflict = $this->createProject($admin, 'Conflicting project');
        $switched = $this->cookieRequest('POST', '/api/v1/workspaces/' . $targetId . '/switch', $admin['cookie'], [], $admin['csrf']);
        self::assertSame(200, $switched->status);
        self::assertSame(1, preg_match('/^tangent_session=([a-f0-9]+);/', $switched->headers['set-cookie'][0], $match));
        $cookies = ['tangent_session' => $match[1], 'tangent_workspace' => (string) $targetId];
        $other = $this->request('POST', '/api/v1/projects', ['name' => $conflict['name']], [
            'X-CSRF-Token' => $switched->body['csrf_token'],
        ], $cookies);
        self::assertSame(201, $other->status);

        $source = $this->login($this->adminEmail);
        $response = $this->cookieRequest('DELETE', '/api/v1/workspaces/' . $this->workspaceId, $source['cookie'], [
            'name' => 'Test workspace', 'destination_workspace_id' => $targetId,
        ], $source['csrf']);
        self::assertSame(409, $response->status);
        self::assertSame('project_slug_taken', $response->body['error']['code']);
        $sourceProjects = $this->cookieRequest('GET', '/api/v1/projects', $source['cookie'])->body['projects'];
        self::assertEqualsCanonicalizing([$first['id'], $conflict['id']], array_column($sourceProjects, 'id'));
        self::assertSame([$other->body['project']['id']], array_column($this->request('GET', '/api/v1/projects', cookies: $cookies)->body['projects'], 'id'));
        self::assertSame([], $this->cookieRequest('GET', '/api/v1/workspaces/deleted', $source['cookie'])->body['workspaces']);
    }

    private function createDestination(array $admin): int
    {
        $response = $this->cookieRequest('POST', '/api/v1/workspaces', $admin['cookie'], [
            'name' => 'Destination workspace',
        ], $admin['csrf']);
        self::assertSame(201, $response->status);
        return $response->body['workspace']['id'];
    }

    private function createProject(array $admin, string $name): array
    {
        $response = $this->cookieRequest('POST', '/api/v1/projects', $admin['cookie'], ['name' => $name], $admin['csrf']);
        self::assertSame(201, $response->status);
        return $response->body['project'];
    }
}
