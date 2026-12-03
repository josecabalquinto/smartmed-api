<?php

declare(strict_types=1);

namespace MedCount\Tests\Support;

use MedCount\Database\ConnectionInterface;
use MedCount\Database\DatabaseException;
use MedCount\Database\DatabaseUnavailableException;
use MedCount\Database\QueryResult;
use MedCount\Database\UniqueConstraintException;
use PDO;
use PDOException;
use Throwable;

/**
 * Local PDO SQLite adapter strictly for automated testing.
 * Never used in production entry points.
 */
final class SqlitePdoConnection implements ConnectionInterface
{
    private PDO $pdo;
    private int $txDepth = 0;

    public function __construct(string $dsn = 'sqlite::memory:')
    {
        $this->pdo = new PDO($dsn);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    public function query(string $sql, array $params = []): QueryResult
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $this->bindParams($stmt, $params);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return new QueryResult(
                rows: is_array($rows) ? $rows : [],
                affectedRows: $stmt->rowCount(),
                lastInsertId: null,
            );
        } catch (PDOException $e) {
            $this->rethrowMapped($e);
        }
    }

    public function execute(string $sql, array $params = []): QueryResult
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $this->bindParams($stmt, $params);
            $stmt->execute();
            $lastIdRaw = $this->pdo->lastInsertId();
            $lastId = ($lastIdRaw !== false && $lastIdRaw !== '' && (int) $lastIdRaw > 0)
                ? (int) $lastIdRaw
                : null;

            return new QueryResult(
                rows: [],
                affectedRows: $stmt->rowCount(),
                lastInsertId: $lastId,
            );
        } catch (PDOException $e) {
            $this->rethrowMapped($e);
        }
    }

    public function transaction(callable $callback): mixed
    {
        if ($this->txDepth > 0) {
            $savepoint = 'sp_' . $this->txDepth;
            $this->txDepth++;
            $this->pdo->exec("SAVEPOINT {$savepoint}");
            try {
                $result = $callback($this);
                $this->pdo->exec("RELEASE SAVEPOINT {$savepoint}");
                return $result;
            } catch (Throwable $e) {
                $this->pdo->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
                $this->pdo->exec("RELEASE SAVEPOINT {$savepoint}");
                throw $e;
            } finally {
                $this->txDepth--;
            }
        }

        $this->pdo->exec('BEGIN IMMEDIATE');
        $this->txDepth = 1;
        try {
            $result = $callback($this);
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // Ignore secondary rollback failure.
            }
            throw $e;
        } finally {
            $this->txDepth = 0;
        }
    }

    /**
     * @param list<mixed> $params
     */
    private function bindParams(\PDOStatement $stmt, array $params): void
    {
        foreach (array_values($params) as $index => $value) {
            $pos = $index + 1;
            if ($value === null) {
                $stmt->bindValue($pos, null, PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                $stmt->bindValue($pos, $value ? 1 : 0, PDO::PARAM_INT);
            } elseif (is_int($value)) {
                $stmt->bindValue($pos, $value, PDO::PARAM_INT);
            } else {
                $stmt->bindValue($pos, (string) $value, PDO::PARAM_STR);
            }
        }
    }

    private function rethrowMapped(PDOException $e): never
    {
        $msg = $e->getMessage();
        if (stripos($msg, 'UNIQUE constraint failed') !== false) {
            throw new UniqueConstraintException($msg, 0, $e);
        }
        if (stripos($msg, 'database is locked') !== false || stripos($msg, 'SQLITE_BUSY') !== false) {
            throw new DatabaseUnavailableException($msg, 0, $e);
        }

        throw new DatabaseException($msg, 0, $e);
    }
}
