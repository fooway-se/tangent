<?php

declare(strict_types=1);

namespace Tangent\Modules\GitHub;

interface GitHubApiClient
{
    public function isConfigured(): bool;

    public function isUserAuthorizationConfigured(): bool;

    public function userAuthorizationUrl(string $state, string $redirectUri): string;

    public function canUserAccessInstallation(string $code, int $installationId): bool;

    /** @return array<string, mixed> */
    public function verifyInstallation(int $installationId): array;

    /** @return list<array{id: int, installation_id: int, owner: string, name: string, full_name: string, html_url: string, default_branch: string|null, private: bool}> */
    public function repositories(int $installationId): array;

    /** @return array{id: int, installation_id: int, owner: string, name: string, full_name: string, html_url: string, default_branch: string|null, private: bool} */
    public function repositoryById(int $installationId, int $repositoryId, string $owner, string $repository): array;

    /** @return array<string, mixed> */
    public function pullRequest(int $installationId, int $repositoryId, string $owner, string $repository, int $number): array;
}
