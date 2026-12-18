<?php

declare(strict_types=1);

namespace Tangent\Tests\Integration;

use Tangent\Tests\Support\ApiTestCase;

final class ProjectPrioritizationTest extends ApiTestCase
{
    public function testProjectPriorityDefaultsToNormalAndAdminCanChangeIt(): void
    {
        $projectId = $this->insertProject('Northstar', 'northstar', $this->adminId);
        $admin = $this->login($this->adminEmail);

        $listed = $this->cookieRequest('GET', '/api/v1/projects', $admin['cookie']);
        self::assertSame(200, $listed->status);
        self::assertSame('normal', $listed->body['projects'][0]['priority']);
        self::assertFalse($listed->body['projects'][0]['is_pinned']);

        $updated = $this->cookieRequest(
            'PATCH',
            '/api/v1/projects/' . $projectId,
            $admin['cookie'],
            ['priority' => 'high'],
            $admin['csrf'],
        );
        self::assertSame(200, $updated->status, json_encode($updated->body));
        self::assertSame('high', $updated->body['project']['priority']);

        $listed = $this->cookieRequest('GET', '/api/v1/projects', $admin['cookie']);
        self::assertSame('high', $listed->body['projects'][0]['priority']);
    }

    public function testProjectPriorityRejectsUnknownValuesAndRequiresAdmin(): void
    {
        $projectId = $this->insertProject('Northstar', 'northstar', $this->adminId);
        $membership = $this->pdo->prepare(
            'INSERT INTO project_memberships (workspace_id, project_id, user_id)
             VALUES (:workspace_id, :project_id, :user_id)'
        );
        $membership->execute([
            'workspace_id' => $this->workspaceId,
            'project_id' => $projectId,
            'user_id' => $this->developerId,
        ]);
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);

        $invalid = $this->cookieRequest(
            'PATCH',
            '/api/v1/projects/' . $projectId,
            $admin['cookie'],
            ['priority' => 'urgent'],
            $admin['csrf'],
        );
        self::assertSame(422, $invalid->status);
        self::assertSame('validation_failed', $invalid->body['error']['code']);

        $forbidden = $this->cookieRequest(
            'PATCH',
            '/api/v1/projects/' . $projectId,
            $developer['cookie'],
            ['priority' => 'low'],
            $developer['csrf'],
        );
        self::assertSame(403, $forbidden->status);
    }

    public function testProjectPinsArePersonalAndRequireProjectVisibility(): void
    {
        $visibleProjectId = $this->insertProject('Shared project', 'shared-project', $this->adminId);
        $privateProjectId = $this->insertProject('Private project', 'private-project', $this->adminId);
        $membership = $this->pdo->prepare(
            'INSERT INTO project_memberships (workspace_id, project_id, user_id)
             VALUES (:workspace_id, :project_id, :user_id)'
        );
        $membership->execute([
            'workspace_id' => $this->workspaceId,
            'project_id' => $visibleProjectId,
            'user_id' => $this->developerId,
        ]);
        $admin = $this->login($this->adminEmail);
        $developer = $this->login($this->developerEmail);

        $pinned = $this->cookieRequest(
            'PUT',
            '/api/v1/projects/' . $visibleProjectId . '/pin',
            $admin['cookie'],
            [],
            $admin['csrf'],
        );
        self::assertSame(200, $pinned->status, json_encode($pinned->body));
        self::assertTrue($pinned->body['pinned']);

        $developerProjects = $this->cookieRequest('GET', '/api/v1/projects', $developer['cookie']);
        self::assertSame(200, $developerProjects->status);
        self::assertCount(1, $developerProjects->body['projects']);
        self::assertFalse($developerProjects->body['projects'][0]['is_pinned']);

        $developerPin = $this->cookieRequest(
            'PUT',
            '/api/v1/projects/' . $visibleProjectId . '/pin',
            $developer['cookie'],
            [],
            $developer['csrf'],
        );
        self::assertSame(200, $developerPin->status, json_encode($developerPin->body));
        self::assertTrue($this->cookieRequest('GET', '/api/v1/projects', $developer['cookie'])->body['projects'][0]['is_pinned']);
        $adminProjects = $this->cookieRequest('GET', '/api/v1/projects', $admin['cookie'])->body['projects'];
        self::assertTrue((bool) (array_column($adminProjects, 'is_pinned', 'id')[$visibleProjectId] ?? false));

        $hiddenPin = $this->cookieRequest(
            'PUT',
            '/api/v1/projects/' . $privateProjectId . '/pin',
            $developer['cookie'],
            [],
            $developer['csrf'],
        );
        self::assertSame(404, $hiddenPin->status);

        $unpinned = $this->cookieRequest(
            'DELETE',
            '/api/v1/projects/' . $visibleProjectId . '/pin',
            $developer['cookie'],
            [],
            $developer['csrf'],
        );
        self::assertSame(204, $unpinned->status);
        self::assertFalse($this->cookieRequest('GET', '/api/v1/projects', $developer['cookie'])->body['projects'][0]['is_pinned']);
        $adminProjects = $this->cookieRequest('GET', '/api/v1/projects', $admin['cookie'])->body['projects'];
        self::assertTrue((bool) (array_column($adminProjects, 'is_pinned', 'id')[$visibleProjectId] ?? false));
    }

    public function testProjectPinCannotCrossWorkspaceBoundary(): void
    {
        $account = $this->pdo->prepare('SELECT account_id FROM users WHERE workspace_id = :workspace_id AND id = :user_id');
        $account->execute(['workspace_id' => $this->workspaceId, 'user_id' => $this->adminId]);
        $accountId = (int) $account->fetchColumn();
        $workspace = $this->pdo->prepare('INSERT INTO workspaces (name, slug) VALUES (:name, :slug)');
        $workspace->execute(['name' => 'Other workspace', 'slug' => 'other-' . bin2hex(random_bytes(3))]);
        $otherWorkspaceId = (int) $this->pdo->lastInsertId();
        $user = $this->pdo->prepare(
            'INSERT INTO users (workspace_id, account_id, name, email, role, is_active)
             VALUES (:workspace_id, :account_id, :name, :email, :role, 1)'
        );
        $user->execute([
            'workspace_id' => $otherWorkspaceId,
            'account_id' => $accountId,
            'name' => 'Admin',
            'email' => $this->adminEmail,
            'role' => 'admin',
        ]);
        $otherAdminId = (int) $this->pdo->lastInsertId();
        $otherProjectId = $this->insertProjectInWorkspace($otherWorkspaceId, $otherAdminId);
        $admin = $this->login($this->adminEmail);

        $response = $this->cookieRequest(
            'PUT',
            '/api/v1/projects/' . $otherProjectId . '/pin',
            $admin['cookie'],
            [],
            $admin['csrf'],
        );

        self::assertSame(404, $response->status);
        $pins = $this->pdo->prepare('SELECT COUNT(*) FROM project_pins WHERE project_id = :project_id');
        $pins->execute(['project_id' => $otherProjectId]);
        self::assertSame(0, (int) $pins->fetchColumn());
    }

    private function insertProjectInWorkspace(int $workspaceId, int $creatorId): int
    {
        $project = $this->pdo->prepare(
            'INSERT INTO projects (workspace_id, name, slug, description, status, created_by)
             VALUES (:workspace_id, :name, :slug, :description, :status, :created_by)'
        );
        $project->execute([
            'workspace_id' => $workspaceId,
            'name' => 'Outside project',
            'slug' => 'outside-project',
            'description' => '',
            'status' => 'active',
            'created_by' => $creatorId,
        ]);
        return (int) $this->pdo->lastInsertId();
    }
}
