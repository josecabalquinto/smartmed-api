<?php

declare(strict_types=1);

namespace MedCount\Database;

final class QueryResult
{
    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(
        public readonly array $rows,
        public readonly int $affectedRows,
        public readonly ?int $lastInsertId,
    ) {
    }

    public function first(): ?array
    {
        return $this->rows[0] ?? null;
    }
}
