<?php

declare(strict_types=1);

namespace MedCount\Database;

use MedCount\Clock;
use RuntimeException;

final class Migrator
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly string $migrationsDir,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return list<string> Versions applied in this run
     */
    public function migrate(): array
    {
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version TEXT PRIMARY KEY,
                applied_at TEXT NOT NULL
            )'
        );

        $appliedRows = $this->db->query('SELECT version FROM schema_migrations ORDER BY version ASC')->rows;
        $applied = [];
        foreach ($appliedRows as $row) {
            $applied[(string) $row['version']] = true;
        }

        if (!is_dir($this->migrationsDir)) {
            throw new RuntimeException("Migrations directory not found: {$this->migrationsDir}");
        }

        $files = glob(rtrim($this->migrationsDir, '/\\') . DIRECTORY_SEPARATOR . '*.sql');
        if ($files === false) {
            throw new RuntimeException('Failed to read migrations directory.');
        }
        sort($files, SORT_STRING);

        $newlyApplied = [];
        foreach ($files as $file) {
            $version = basename($file, '.sql');
            if (isset($applied[$version])) {
                continue;
            }

            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException("Failed to read migration file: {$file}");
            }

            $statements = self::splitStatements($sql);
            $now = $this->clock->nowIso();

            $this->db->transaction(function (ConnectionInterface $tx) use ($statements, $version, $now): void {
                foreach ($statements as $stmt) {
                    $tx->execute($stmt);
                }

                $tx->execute(
                    'INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)',
                    [$version, $now]
                );
            });

            $newlyApplied[] = $version;
        }

        return $newlyApplied;
    }

    /**
     * Split a SQL script into individual statements while respecting single-quoted strings and comments.
     *
     * @return list<string>
     */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $length = strlen($sql);
        $inSingleQuote = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $length; $i++) {
            $ch = $sql[$i];
            $next = ($i + 1 < $length) ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                    $buffer .= $ch;
                }
                continue;
            }

            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }

            if ($inSingleQuote) {
                $buffer .= $ch;
                if ($ch === "'" && $next === "'") {
                    $buffer .= $next;
                    $i++;
                } elseif ($ch === "'") {
                    $inSingleQuote = false;
                }
                continue;
            }

            if ($ch === '-' && $next === '-') {
                $inLineComment = true;
                $i++;
                continue;
            }

            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }

            if ($ch === "'") {
                $inSingleQuote = true;
                $buffer .= $ch;
                continue;
            }

            if ($ch === ';') {
                $trimmed = trim($buffer);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        $trimmed = trim($buffer);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }
}
