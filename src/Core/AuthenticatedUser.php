<?php

declare(strict_types=1);

namespace Tangent\Core;

final class AuthenticatedUser
{
    /**
     * @param list<int> $agentProjectIds
     * @param list<string> $agentCapabilities
     */
    public function __construct(
        public readonly int $id,
        public readonly int $workspaceId,
        public readonly string $name,
        public readonly string $email,
        public readonly string $role,
        public readonly string $authenticationMethod,
        public readonly int $tokenId,
        public readonly ?string $csrfHash,
        public readonly int $accountId = 0,
        public readonly ?int $agentId = null,
        public readonly ?string $agentName = null,
        public readonly array $agentProjectIds = [],
        public readonly array $agentCapabilities = [],
        public readonly bool $workspacePendingDeletion = false,
    ) {
    }

    public function isAgent(): bool
    {
        return $this->agentId !== null;
    }

    /**
     * @return array{id: int, workspace_id: int, name: string, email: string, role: string, workspace_pending_deletion?: bool}|array{id: int, workspace_id: int, name: string, role: string, principal_type: string}
     */
    public function publicData(): array
    {
        if ($this->agentId !== null) {
            return [
                'id' => $this->agentId,
                'workspace_id' => $this->workspaceId,
                'name' => $this->agentName ?? 'Agent',
                'role' => 'agent',
                'principal_type' => 'agent',
            ];
        }

        return [
            'id' => $this->id,
            'workspace_id' => $this->workspaceId,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            ...($this->workspacePendingDeletion ? ['workspace_pending_deletion' => true] : []),
        ];
    }
}
