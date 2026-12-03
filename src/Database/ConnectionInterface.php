<?php

declare(strict_types=1);

namespace MedCount\Database;

interface ConnectionInterface
{
    /**
     * Execute a SELECT (or RETURNING) query with positional parameters.
     *
     * @param list<mixed> $params
     */
    public function query(string $sql, array $params = []): QueryResult;

    /**
     * Execute an INSERT/UPDATE/DELETE/DDL statement with positional parameters.
     *
     * @param list<mixed> $params
     */
    public function execute(string $sql, array $params = []): QueryResult;

    /**
     * Execute a callback inside an ACID transaction.
     *
     * @template T
     * @param callable(ConnectionInterface): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed;
}
