<?php

declare(strict_types=1);

namespace Tangent\Modules\Auth;

use PDO;
use PDOException;
use Tangent\Core\ApiException;

/**
 * @phpstan-type AuthIdentity array{id: int|string, workspace_id: int|string, account_id: int|string, name: string, email: string, password_hash: string, role: string, is_active: int|string|bool}
 * @phpstan-type WorkspaceMember array{id: int|string, workspace_id: int|string, account_id: int|string, name: string, email: string, role: string, is_active: int|string|bool, created_at: string}
 * @phpstan-type AccountMember array{id: int|string, workspace_id: int|string, account_id: int|string, name: string, email: string, role: string, is_active: int|string|bool}
 * @phpstan-type WorkspaceUser array{id: int|string, workspace_id: int|string, name: string, email: string, role: string, is_active: int|string|bool, created_at: string}
 * @phpstan-type AccountCredential array{account_id: int|string, email: string, password_hash: string}
 * @phpstan-type AccountPassword array{id: int|string, password_hash: string}
 */
final class UserRepository
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly PasswordSecurity $passwords,
    ) {
    }

    /** @return AuthIdentity|null */
    public function findByEmail(int $workspaceId, string $email): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.workspace_id, u.account_id, u.name, ua.email, ua.password_hash, u.role, u.is_active
             FROM users u
             INNER JOIN user_accounts ua ON ua.id = u.account_id
             WHERE u.workspace_id = :workspace_id AND ua.email = :email
             LIMIT 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'email' => self::normalizeEmail($email)]);
        /** @var AuthIdentity|false $user */
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        return $user === false ? null : $user;
    }

    public function deleteMembershipsForWorkspace(int $workspaceId): void
    {
        $this->pdo->prepare('DELETE FROM users WHERE workspace_id = :workspace_id')
            ->execute(['workspace_id' => $workspaceId]);
    }

    /** @return WorkspaceMember|null */
    public function findById(int $workspaceId, int $userId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.workspace_id, u.account_id, u.name, ua.email, u.role, u.is_active, u.created_at
             FROM users u
             INNER JOIN user_accounts ua ON ua.id = u.account_id
             WHERE u.workspace_id = :workspace_id AND u.id = :id
             LIMIT 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'id' => $userId]);
        /** @var WorkspaceMember|false $user */
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        return $user === false ? null : $user;
    }

    /** @return list<WorkspaceUser> */
    public function list(int $workspaceId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.workspace_id, u.name, ua.email, u.role, u.is_active, u.created_at
             FROM users u
             INNER JOIN user_accounts ua ON ua.id = u.account_id
             WHERE u.workspace_id = :workspace_id
             ORDER BY u.name, u.id'
        );
        $statement->execute(['workspace_id' => $workspaceId]);
        /** @var list<WorkspaceUser> $users */
        $users = $statement->fetchAll(PDO::FETCH_ASSOC);
        return $users;
    }

    public function countActiveAdmins(int $workspaceId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM users WHERE workspace_id = :workspace_id AND role = :role AND is_active = 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'role' => 'admin']);
        return (int) $statement->fetchColumn();
    }

    public function setActive(int $workspaceId, int $userId, bool $isActive): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE users SET is_active = :is_active WHERE workspace_id = :workspace_id AND id = :id'
        );
        $statement->execute([
            'is_active' => $isActive ? 1 : 0,
            'workspace_id' => $workspaceId,
            'id' => $userId,
        ]);
    }

    public function setRole(int $workspaceId, int $userId, string $role): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE users SET role = :role WHERE workspace_id = :workspace_id AND id = :id'
        );
        $statement->execute([
            'role' => $role,
            'workspace_id' => $workspaceId,
            'id' => $userId,
        ]);
    }

    /** @return AccountCredential|null */
    public function findAccountByEmail(string $email): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id AS account_id, email, password_hash
             FROM user_accounts
             WHERE email = :email
             LIMIT 1'
        );
        $statement->execute(['email' => self::normalizeEmail($email)]);
        /** @var AccountCredential|false $account */
        $account = $statement->fetch(PDO::FETCH_ASSOC);
        return $account === false ? null : $account;
    }

    /** @return AccountMember|null */
    public function findAccountMember(int $workspaceId, int $accountId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.workspace_id, u.account_id, u.name, ua.email, u.role, u.is_active
             FROM users u
             INNER JOIN user_accounts ua ON ua.id = u.account_id
             WHERE u.workspace_id = :workspace_id AND u.account_id = :account_id
             LIMIT 1'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'account_id' => $accountId]);
        /** @var AccountMember|false $user */
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        return $user === false ? null : $user;
    }

    /** @return AccountMember|null */
    public function findAccountMemberForUpdate(int $workspaceId, int $accountId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, workspace_id, account_id, name, email, role, is_active
             FROM users
             WHERE workspace_id = :workspace_id AND account_id = :account_id
             LIMIT 1 FOR UPDATE'
        );
        $statement->execute(['workspace_id' => $workspaceId, 'account_id' => $accountId]);
        /** @var AccountMember|false $user */
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        return $user === false ? null : $user;
    }

    /**
     * @return array<int|string, array{id: int|string, source_role: string, source_active: int|string|bool, target_id: int|string|null, target_role: string|null, target_active: int|string|bool|null}>
     */
    public function projectTransferDirectory(int $sourceId, int $destinationId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT source.id, source.role AS source_role, source.is_active AS source_active,
                    target.id AS target_id, target.role AS target_role, target.is_active AS target_active
             FROM users source
             LEFT JOIN users target ON target.account_id = source.account_id AND target.workspace_id = :target_id
             WHERE source.workspace_id = :source_id'
        );
        $statement->execute(['source_id' => $sourceId, 'target_id' => $destinationId]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return array_column($rows, null, 'id');
    }

    public function copyInactiveProjectAuthor(int $sourceId, int $userId, int $destinationId): int
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO users (workspace_id, account_id, name, email, role, is_active)
             SELECT :target_id, u.account_id, u.name, a.email, 'guest', 0
             FROM users u INNER JOIN user_accounts a ON a.id = u.account_id
             WHERE u.workspace_id = :source_id AND u.id = :user_id"
        );
        $statement->execute(['source_id' => $sourceId, 'target_id' => $destinationId, 'user_id' => $userId]);
        return (int) $this->pdo->lastInsertId();
    }

    public function copyAdminMembership(int $sourceWorkspaceId, int $sourceUserId, int $targetWorkspaceId, int $accountId): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO users (workspace_id, account_id, name, email, role, is_active)
             SELECT :target_workspace_id, u.account_id, u.name, ua.email, :role, u.is_active
             FROM users u
             INNER JOIN user_accounts ua ON ua.id = u.account_id
             WHERE u.workspace_id = :source_workspace_id AND u.id = :source_user_id
               AND u.account_id = :account_id AND u.is_active = 1'
        );
        $statement->execute([
            'target_workspace_id' => $targetWorkspaceId,
            'role' => 'admin',
            'source_workspace_id' => $sourceWorkspaceId,
            'source_user_id' => $sourceUserId,
            'account_id' => $accountId,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new ApiException(404, 'not_found', 'The workspace member was not found.');
        }
        return (int) $this->pdo->lastInsertId();
    }

    /** @return WorkspaceMember */
    public function createWorkspaceUser(int $workspaceId, string $name, string $email, string $password, string $role): array
    {
        if (!in_array($role, ['developer', 'guest'], true)) {
            throw new ApiException(422, 'validation_failed', 'Workspace users can only be developers or guests.');
        }
        if ($this->findAccountByEmail($email) !== null) {
            throw new ApiException(409, 'account_exists', 'This email already has an account. Invite the existing account to this workspace.');
        }

        return $this->createAccountAndMembership($workspaceId, $name, $email, $password, $role);
    }

    /** @return WorkspaceMember */
    public function createAdmin(int $workspaceId, string $name, string $email, string $password): array
    {
        return $this->createAccountAndMembership($workspaceId, $name, $email, $password, 'admin');
    }

    /** @return WorkspaceMember */
    public function createMembershipForAccount(int $workspaceId, int $accountId, string $name, string $email, string $role): array
    {
        $account = $this->findAccountByEmail($email);
        if ($account === null || (int) $account['account_id'] !== $accountId) {
            throw new ApiException(409, 'account_changed', 'The invited account is no longer available.');
        }
        $statement = $this->pdo->prepare(
            'INSERT INTO users (workspace_id, account_id, name, email, role, is_active)
             VALUES (:workspace_id, :account_id, :name, :email, :role, 1)'
        );
        try {
            $statement->execute([
                'workspace_id' => $workspaceId,
                'account_id' => $accountId,
                'name' => trim($name),
                'email' => self::normalizeEmail($email),
                'role' => $role,
            ]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new ApiException(409, 'membership_exists', 'This account is already a member of the workspace.');
            }
            throw $exception;
        }
        // Keep the existing fallback in case the inserted row cannot be selected again.
        // @phpstan-ignore return.type
        return $this->findById($workspaceId, (int) $this->pdo->lastInsertId()) ?? [];
    }

    public function updateAccountPassword(int $accountId, string $password): void
    {
        $statement = $this->pdo->prepare('UPDATE user_accounts SET password_hash = :password_hash WHERE id = :id');
        $statement->execute(['password_hash' => $this->passwords->hash($password), 'id' => $accountId]);
    }

    /** @return AccountPassword|null */
    public function findAccountPasswordForUpdate(int $accountId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, password_hash FROM user_accounts WHERE id = :id LIMIT 1 FOR UPDATE'
        );
        $statement->execute(['id' => $accountId]);
        /** @var AccountPassword|false $account */
        $account = $statement->fetch(PDO::FETCH_ASSOC);
        return $account === false ? null : $account;
    }

    /** @return WorkspaceMember */
    private function createAccountAndMembership(int $workspaceId, string $name, string $email, string $password, string $role): array
    {
        $normalizedEmail = self::normalizeEmail($email);
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $account = $this->pdo->prepare(
                'INSERT INTO user_accounts (email, password_hash) VALUES (:email, :password_hash)'
            );
            $account->execute([
                'email' => $normalizedEmail,
                'password_hash' => $this->passwords->hash($password),
            ]);
            $accountId = (int) $this->pdo->lastInsertId();
            $statement = $this->pdo->prepare(
                'INSERT INTO users (workspace_id, account_id, name, email, role, is_active)
                 VALUES (:workspace_id, :account_id, :name, :email, :role, 1)'
            );
            $statement->execute([
                'workspace_id' => $workspaceId,
                'account_id' => $accountId,
                'name' => trim($name),
                'email' => $normalizedEmail,
                'role' => $role,
            ]);
            $userId = (int) $this->pdo->lastInsertId();
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            // Keep the existing fallback in case the inserted row cannot be selected again.
            // @phpstan-ignore return.type
            return $this->findById($workspaceId, $userId) ?? [];
        } catch (PDOException $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                throw new ApiException(409, 'email_taken', 'A user with this email already exists.');
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }
}
