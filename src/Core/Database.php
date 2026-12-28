<?php

declare(strict_types=1);

namespace Tangent\Core;

use PDO;
use Throwable;

final class Database
{
    public function __construct(private readonly PDO $connection)
    {
        $this->connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->connection->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $this->connection->exec("SET time_zone = '+00:00'");
    }

    public static function connect(
        string $host,
        int $port,
        string $database,
        string $username,
        string $password,
    ): self {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database);
        return new self(new PDO($dsn, $username, $password));
    }

    public function pdo(): PDO
    {
        return $this->connection;
    }

    /**
     * Join an existing transaction, using a savepoint when the caller needs
     * its work rolled back independently.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function transaction(PDO $pdo, callable $work, ?string $savepoint = null): mixed
    {
        if ($savepoint !== null && preg_match('/^[a-z_][a-z0-9_]*$/D', $savepoint) !== 1) {
            throw new \InvalidArgumentException('Invalid transaction savepoint name.');
        }

        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        } elseif ($savepoint !== null) {
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $result = $work();
            if ($ownsTransaction) {
                $pdo->commit();
            } elseif ($savepoint !== null) {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $result;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                if ($ownsTransaction) {
                    $pdo->rollBack();
                } elseif ($savepoint !== null) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                }
            }
            throw $exception;
        }
    }

    /**
     * @param array<array-key, int> $ids
     * @return array{string, array<string, int>}
     */
    public static function integerList(array $ids, string $prefix): array
    {
        $placeholders = [];
        $parameters = [];
        foreach (array_values($ids) as $index => $id) {
            $name = $prefix . '_' . $index;
            $placeholders[] = ':' . $name;
            $parameters[$name] = $id;
        }
        return [implode(', ', $placeholders), $parameters];
    }
}
