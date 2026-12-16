<?php

declare(strict_types=1);

namespace Tangent\Tests\Integration;

use Tangent\Tests\Support\ApiTestCase;

final class WorkspaceRenameTest extends ApiTestCase
{
    public function testAdminCanRenameCurrentWorkspaceWithoutChangingIdOrSlug(): void
    {
        $admin = $this->login($this->adminEmail);
        $original = $this->cookieRequest('GET', '/api/v1/workspaces', $admin['cookie'])->body['workspaces'][0];
        $expected = [...$original, 'name' => 'Nytt arbetsrum'];
        $path = '/api/v1/workspaces/' . $this->workspaceId;

        foreach (['  Nytt arbetsrum  ', 'Nytt arbetsrum'] as $name) {
            $response = $this->cookieRequest('PATCH', $path, $admin['cookie'], [
                'name' => $name,
                'id' => $this->workspaceId + 1,
                'slug' => 'replacement-slug',
            ], $admin['csrf']);
            self::assertSame(200, $response->status, json_encode($response->body));
            self::assertSame($expected, $response->body['workspace']);
        }

        $listed = $this->cookieRequest('GET', '/api/v1/workspaces', $admin['cookie']);
        self::assertSame([$expected], $listed->body['workspaces']);
    }

    public function testRenameRejectsNonAdminsAndTargetsOutsideActiveWorkspace(): void
    {
        $guestEmail = 'guest@example.test';
        $admin = $this->login($this->adminEmail);
        $guest = $this->cookieRequest('POST', '/api/v1/users', $admin['cookie'], [
            'name' => 'Guest',
            'email' => $guestEmail,
            'password' => $this->password,
            'role' => 'guest',
        ], $admin['csrf']);
        self::assertSame(201, $guest->status, json_encode($guest->body));
        $other = $this->cookieRequest('POST', '/api/v1/workspaces', $admin['cookie'], [
            'name' => 'Other workspace',
        ], $admin['csrf'])->body['workspace'];
        $path = '/api/v1/workspaces/' . $this->workspaceId;

        foreach ([$this->developerEmail, $guestEmail] as $email) {
            $member = $this->login($email);
            self::assertSame(403, $this->cookieRequest('PATCH', $path, $member['cookie'], [
                'name' => 'Forbidden rename',
            ], $member['csrf'])->status);
        }
        self::assertSame(403, $this->cookieRequest('PATCH', '/api/v1/workspaces/' . $other['id'], $admin['cookie'], [
            'name' => 'Cross-workspace rename',
        ], $admin['csrf'])->status);
        $listed = $this->cookieRequest('GET', '/api/v1/workspaces', $admin['cookie']);
        self::assertSame(['Other workspace', 'Test workspace'], array_column($listed->body['workspaces'], 'name'));
    }

    public function testRenameRejectsInvalidNamesAndRequiresCsrf(): void
    {
        $admin = $this->login($this->adminEmail);
        $path = '/api/v1/workspaces/' . $this->workspaceId;

        self::assertSame(403, $this->cookieRequest('PATCH', $path, $admin['cookie'], ['name' => 'Valid name'])->status);
        foreach ([[], ['name' => ' a '], ['name' => 123], ['name' => str_repeat('å', 121)]] as $body) {
            self::assertSame(422, $this->cookieRequest('PATCH', $path, $admin['cookie'], $body, $admin['csrf'])->status);
        }

        $listed = $this->cookieRequest('GET', '/api/v1/workspaces', $admin['cookie']);
        self::assertSame('Test workspace', $listed->body['workspaces'][0]['name']);
    }
}
