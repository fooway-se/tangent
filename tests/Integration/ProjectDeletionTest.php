<?php

declare(strict_types=1);

namespace Tangent\Tests\Integration;

use Tangent\Modules\Projects\ProjectDeletion;
use Tangent\Modules\Projects\ProjectRepository;
use Tangent\Tests\Support\ApiTestCase;

final class ProjectDeletionTest extends ApiTestCase
{
    public function testProjectDeletionRequiresAnAdminSessionAndExactNameAndIsWorkspaceScoped(): void
    {
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);
        $project = $this->project($admin);
        $path = '/api/v1/projects/' . $project['id'];
        $body = ['name' => $project['name']];
        self::assertSame(403, $this->cookieRequest('DELETE', $path, $developer['cookie'], $body, $developer['csrf'])->status);
        self::assertSame(403, $this->cookieRequest('DELETE', $path, $admin['cookie'], $body)->status);
        self::assertSame(403, $this->cookieRequest('GET', '/api/v1/projects/deleted', $developer['cookie'])->status);
        self::assertSame(403, $this->cookieRequest('POST', $path . '/restore', $developer['cookie'], [], $developer['csrf'])->status);
        self::assertSame(422, $this->cookieRequest('DELETE', $path, $admin['cookie'], ['name' => 'project to delete'], $admin['csrf'])->status);
        $other = $this->cookieRequest('POST', '/api/v1/workspaces', $admin['cookie'], ['name' => 'Other workspace'], $admin['csrf'])->body['workspace'];
        $switched = $this->cookieRequest('POST', '/api/v1/workspaces/' . $other['id'] . '/switch', $admin['cookie'], [], $admin['csrf']);
        self::assertSame(200, $switched->status);
        self::assertSame(1, preg_match('/^tangent_session=([a-f0-9]+);/', $switched->headers['set-cookie'][0], $match));
        $cookies = ['tangent_session' => $match[1], 'tangent_workspace' => (string) $other['id']];
        $headers = ['X-CSRF-Token' => $switched->body['csrf_token']];
        self::assertSame(404, $this->request('DELETE', $path, $body, $headers, $cookies)->status);
        self::assertSame(404, $this->request('POST', $path . '/restore', headers: $headers, cookies: $cookies)->status);
        self::assertSame([], $this->request('GET', '/api/v1/projects/deleted', cookies: $cookies)->body['projects']);
    }

    public function testDeletedProjectHidesItsDataAndRestorePreservesTheProjectAndItsPriorState(): void
    {
        $admin = $this->login($this->adminEmail);
        $project = $this->project($admin);
        $id = $project['id'];
        $path = '/api/v1/projects/' . $id;
        $guestEmail = 'project-guest@example.test';
        $guestId = $this->cookieRequest('POST', '/api/v1/users', $admin['cookie'], [
            'name' => 'Project guest', 'email' => $guestEmail, 'password' => $this->password, 'role' => 'guest',
        ], $admin['csrf'])->body['user']['id'];
        self::assertSame(200, $this->cookieRequest('PUT', $path . '/members/' . $guestId, $admin['cookie'], [], $admin['csrf'])->status);
        $guest = $this->login($guestEmail);
        $issue = $this->cookieRequest('POST', $path . '/issues', $admin['cookie'], ['title' => 'Project task'], $admin['csrf'])->body['issue'];
        self::assertSame(201, $this->cookieRequest('POST', $path . '/messages', $admin['cookie'], ['body' => 'Project conversation'], $admin['csrf'])->status);
        self::assertSame(200, $this->cookieRequest('PATCH', $path, $admin['cookie'], ['status' => 'archived'], $admin['csrf'])->status);

        $deleted = $this->cookieRequest('DELETE', $path, $admin['cookie'], ['name' => $project['name']], $admin['csrf']);
        self::assertSame(200, $deleted->status, json_encode($deleted->body));
        self::assertEqualsWithDelta(time() + 7 * 86400, strtotime($deleted->body['project']['purge_after']), 5);
        self::assertSame([], $this->cookieRequest('GET', '/api/v1/projects', $admin['cookie'])->body['projects']);
        self::assertSame([], $this->cookieRequest('GET', '/api/v1/projects', $guest['cookie'])->body['projects']);
        self::assertSame(404, $this->cookieRequest('GET', $path . '/client-view', $guest['cookie'])->status);
        self::assertSame(404, $this->cookieRequest('GET', $path . '/messages', $admin['cookie'])->status);
        self::assertSame(404, $this->cookieRequest('GET', '/api/v1/issues/' . $issue['id'] . '/discussion', $admin['cookie'])->status);
        self::assertSame([$deleted->body['project']], $this->cookieRequest('GET', '/api/v1/projects/deleted', $admin['cookie'])->body['projects']);
        $restored = $this->cookieRequest('POST', $path . '/restore', $admin['cookie'], [], $admin['csrf']);
        self::assertSame(200, $restored->status, json_encode($restored->body));
        self::assertSame($id, $restored->body['project']['id']);
        self::assertSame($project['slug'], $restored->body['project']['slug']);
        self::assertSame('archived', $restored->body['project']['status']);
        self::assertSame('active', $restored->body['project']['archived_from_status']);
        self::assertSame(200, $this->cookieRequest('GET', $path . '/client-view', $guest['cookie'])->status);
        self::assertSame([$issue['id']], array_column($this->cookieRequest('GET', $path . '/issues', $admin['cookie'])->body['issues'], 'id'));
        self::assertSame(['Project conversation'], array_column($this->cookieRequest('GET', $path . '/messages', $admin['cookie'])->body['messages'], 'body'));
    }

    public function testPurgeRemovesExpiredProjectAndMilestoneIssuesAndUnblocksWorkspaceDeletion(): void
    {
        $admin = $this->login($this->adminEmail);
        $project = $this->project($admin);
        $id = $project['id'];
        $path = '/api/v1/projects/' . $id;
        $milestone = $this->cookieRequest('POST', $path . '/milestones', $admin['cookie'], ['name' => 'First milestone'], $admin['csrf'])->body['milestone'];
        $issue = $this->cookieRequest('POST', $path . '/issues', $admin['cookie'], [
            'title' => 'Milestone issue', 'milestone_id' => $milestone['id'],
        ], $admin['csrf'])->body['issue'];
        self::assertSame($milestone['id'], $issue['milestone_id']);
        self::assertSame(201, $this->cookieRequest('POST', '/api/v1/workspaces', $admin['cookie'], ['name' => 'Fallback workspace'], $admin['csrf'])->status);
        self::assertSame(200, $this->cookieRequest('DELETE', $path, $admin['cookie'], ['name' => $project['name']], $admin['csrf'])->status);
        $workspacePath = '/api/v1/workspaces/' . $this->workspaceId;
        $this->assertSame(409, $this->cookieRequest('DELETE', $workspacePath, $admin['cookie'], ['name' => 'Test workspace'], $admin['csrf'])->status);

        $deletion = new ProjectDeletion($this->pdo, new ProjectRepository($this->pdo));
        self::assertSame(0, $deletion->purgeExpired());
        $this->pdo->prepare('UPDATE projects SET purge_after = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE workspace_id = :workspace_id AND id = :id')
            ->execute(['workspace_id' => $this->workspaceId, 'id' => $id]);
        self::assertSame([], $this->cookieRequest('GET', '/api/v1/projects/deleted', $admin['cookie'])->body['projects']);
        self::assertSame(404, $this->cookieRequest('POST', $path . '/restore', $admin['cookie'], [], $admin['csrf'])->status);
        self::assertSame(1, $deletion->purgeExpired());
        self::assertSame(0, $deletion->purgeExpired());
        $issueQuery = $this->pdo->prepare('SELECT id FROM issues WHERE workspace_id = :workspace_id AND id = :id');
        $issueQuery->execute(['workspace_id' => $this->workspaceId, 'id' => $issue['id']]);
        self::assertFalse($issueQuery->fetchColumn());
        self::assertSame(200, $this->cookieRequest('DELETE', $workspacePath, $admin['cookie'], ['name' => 'Test workspace'], $admin['csrf'])->status);
    }

    private function project(array $admin): array
    {
        $response = $this->cookieRequest('POST', '/api/v1/projects', $admin['cookie'], ['name' => 'Project to delete'], $admin['csrf']);
        self::assertSame(201, $response->status, json_encode($response->body));
        return $response->body['project'];
    }
}
