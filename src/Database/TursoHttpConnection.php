<?php

declare(strict_types=1);

namespace MedCount\Database;

use InvalidArgumentException;
use Throwable;

/**
 * Pure-PHP Turso / libSQL client using the official Hrana v2 over HTTP pipeline API (/v2/pipeline).
 * Supports positional parameterized queries and interactive ACID transactions via Hrana stream batons.
 */
final class TursoHttpConnection implements ConnectionInterface
{
    private string $baseUrl;
    private ?string $activeBaton = null;
    private ?string $activeStreamUrl = null;
    private int $txDepth = 0;

    public function __construct(
        string $databaseUrl,
        private readonly string $authToken,
        private readonly int $timeoutSeconds = 5,
    ) {
        $normalized = trim($databaseUrl);
        if ($normalized === '') {
            throw new InvalidArgumentException('TURSO_DATABASE_URL must not be empty.');
        }

        if (str_starts_with($normalized, 'libsql://')) {
            $normalized = 'https://' . substr($normalized, strlen('libsql://'));
        }

        $parts = parse_url($normalized);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            throw new InvalidArgumentException('Invalid TURSO_DATABASE_URL format.');
        }

        $this->baseUrl = rtrim($normalized, '/');
    }

    public function query(string $sql, array $params = []): QueryResult
    {
        return $this->runStatement($sql, $params);
    }

    public function execute(string $sql, array $params = []): QueryResult
    {
        return $this->runStatement($sql, $params);
    }

    public function transaction(callable $callback): mixed
    {
        if ($this->txDepth > 0) {
            $savepoint = 'sp_' . $this->txDepth;
            $this->txDepth++;
            $this->runStatement("SAVEPOINT {$savepoint}", []);
            try {
                $result = $callback($this);
                $this->runStatement("RELEASE SAVEPOINT {$savepoint}", []);
                return $result;
            } catch (Throwable $e) {
                try {
                    $this->runStatement("ROLLBACK TO SAVEPOINT {$savepoint}", []);
                    $this->runStatement("RELEASE SAVEPOINT {$savepoint}", []);
                } catch (Throwable) {
                    // Preserve original exception.
                }
                throw $e;
            } finally {
                $this->txDepth--;
            }
        }

        $this->beginInteractiveTransaction();
        $this->txDepth = 1;

        try {
            $result = $callback($this);
            $this->commitInteractiveTransaction();
            return $result;
        } catch (Throwable $e) {
            $this->rollbackInteractiveTransaction();
            throw $e;
        } finally {
            $this->txDepth = 0;
            $this->activeBaton = null;
            $this->activeStreamUrl = null;
        }
    }

    /**
     * @param list<mixed> $params
     */
    private function runStatement(string $sql, array $params): QueryResult
    {
        if ($this->activeBaton !== null) {
            $payload = [
                'baton' => $this->activeBaton,
                'requests' => [
                    [
                        'type' => 'execute',
                        'stmt' => $this->encodeStatement($sql, $params),
                    ],
                ],
            ];

            $response = $this->sendPipeline($this->activeStreamUrl ?? $this->baseUrl, $payload);
            $this->updateStreamState($response);

            return $this->parseExecuteResult($response['results'][0] ?? null);
        }

        // Stateless single-roundtrip pipeline: enforce foreign keys, execute statement, and close stream.
        $payload = [
            'requests' => [
                [
                    'type' => 'execute',
                    'stmt' => ['sql' => 'PRAGMA foreign_keys = ON'],
                ],
                [
                    'type' => 'execute',
                    'stmt' => $this->encodeStatement($sql, $params),
                ],
                [
                    'type' => 'close',
                ],
            ],
        ];

        $response = $this->sendPipeline($this->baseUrl, $payload);
        $this->assertOkResult($response['results'][0] ?? null);

        return $this->parseExecuteResult($response['results'][1] ?? null);
    }

    private function beginInteractiveTransaction(): void
    {
        $payload = [
            'requests' => [
                [
                    'type' => 'execute',
                    'stmt' => ['sql' => 'PRAGMA foreign_keys = ON'],
                ],
                [
                    'type' => 'execute',
                    'stmt' => ['sql' => 'BEGIN IMMEDIATE'],
                ],
            ],
        ];

        $response = $this->sendPipeline($this->baseUrl, $payload);
        $this->assertOkResult($response['results'][0] ?? null);
        $this->assertOkResult($response['results'][1] ?? null);

        $baton = $response['baton'] ?? null;
        if (!is_string($baton) || $baton === '') {
            throw new DatabaseUnavailableException('Database did not return a transaction stream baton.');
        }

        $this->activeBaton = $baton;
        $baseUrl = $response['base_url'] ?? null;
        $this->activeStreamUrl = (is_string($baseUrl) && $baseUrl !== '') ? rtrim($baseUrl, '/') : $this->baseUrl;
    }

    private function commitInteractiveTransaction(): void
    {
        if ($this->activeBaton === null) {
            return;
        }

        $payload = [
            'baton' => $this->activeBaton,
            'requests' => [
                [
                    'type' => 'execute',
                    'stmt' => ['sql' => 'COMMIT'],
                ],
                [
                    'type' => 'close',
                ],
            ],
        ];

        $response = $this->sendPipeline($this->activeStreamUrl ?? $this->baseUrl, $payload);
        $this->assertOkResult($response['results'][0] ?? null);
    }

    private function rollbackInteractiveTransaction(): void
    {
        if ($this->activeBaton === null) {
            return;
        }

        $payload = [
            'baton' => $this->activeBaton,
            'requests' => [
                [
                    'type' => 'execute',
                    'stmt' => ['sql' => 'ROLLBACK'],
                ],
                [
                    'type' => 'close',
                ],
            ],
        ];

        try {
            $this->sendPipeline($this->activeStreamUrl ?? $this->baseUrl, $payload);
        } catch (Throwable) {
            // Stream may already be closed or timed out; ignore secondary error during rollback.
        }
    }

    /**
     * @param array<string, mixed> $response
     */
    private function updateStreamState(array $response): void
    {
        $baton = $response['baton'] ?? null;
        $this->activeBaton = (is_string($baton) && $baton !== '') ? $baton : null;

        $baseUrl = $response['base_url'] ?? null;
        if (is_string($baseUrl) && $baseUrl !== '') {
            $this->activeStreamUrl = rtrim($baseUrl, '/');
        }
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>
     */
    private function encodeStatement(string $sql, array $params): array
    {
        $stmt = ['sql' => $sql];
        if ($params !== []) {
            $stmt['args'] = array_map(fn (mixed $value): array => $this->encodeArg($value), $params);
        }

        return $stmt;
    }

    /**
     * @return array<string, mixed>
     */
    private function encodeArg(mixed $value): array
    {
        if ($value === null) {
            return ['type' => 'null'];
        }
        if (is_bool($value)) {
            return ['type' => 'integer', 'value' => $value ? '1' : '0'];
        }
        if (is_int($value)) {
            return ['type' => 'integer', 'value' => (string) $value];
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('Non-finite float parameter cannot be encoded.');
            }
            return ['type' => 'float', 'value' => $value];
        }

        return ['type' => 'text', 'value' => (string) $value];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sendPipeline(string $targetBaseUrl, array $payload): array
    {
        $endpoint = $targetBaseUrl . '/v2/pipeline';
        $jsonBody = json_encode($payload, JSON_THROW_ON_ERROR);

        $ch = curl_init($endpoint);
        if ($ch === false) {
            throw new DatabaseUnavailableException('Failed to initialize HTTP client for database connection.');
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->authToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->authToken;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => $this->timeoutSeconds,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $rawResponse = curl_exec($ch);
        $curlErrNo = curl_errno($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResponse === false || $curlErrNo !== 0) {
            throw new DatabaseUnavailableException('Database connection failed or timed out.');
        }

        if ($httpCode >= 500 || $httpCode === 429) {
            throw new DatabaseUnavailableException('Database service is temporarily unavailable.');
        }

        if ($httpCode === 401 || $httpCode === 403) {
            throw new DatabaseUnavailableException('Database authentication failed.');
        }

        $decoded = json_decode((string) $rawResponse, true);
        if (!is_array($decoded)) {
            throw new DatabaseUnavailableException('Invalid response received from database service.');
        }

        if (($decoded['type'] ?? null) === 'response_error' || ($httpCode >= 400 && !isset($decoded['results']))) {
            $message = is_string($decoded['message'] ?? null) ? $decoded['message'] : 'Database pipeline error.';
            if ($httpCode >= 500 || str_contains(strtolower($message), 'unavailable')) {
                throw new DatabaseUnavailableException($message);
            }
            throw new DatabaseException($message);
        }

        if (!isset($decoded['results']) || !is_array($decoded['results'])) {
            throw new DatabaseUnavailableException('Malformed pipeline response from database service.');
        }

        return $decoded;
    }

    /**
     * @param mixed $item
     */
    private function assertOkResult(mixed $item): void
    {
        if (!is_array($item)) {
            throw new DatabaseUnavailableException('Missing pipeline step result.');
        }

        if (($item['type'] ?? null) === 'error') {
            $message = is_string($item['error']['message'] ?? null) ? $item['error']['message'] : 'Database statement failed.';
            $this->throwMappedSqlError($message);
        }

        if (($item['type'] ?? null) !== 'ok') {
            throw new DatabaseUnavailableException('Unexpected pipeline step status.');
        }
    }

    /**
     * @param mixed $item
     */
    private function parseExecuteResult(mixed $item): QueryResult
    {
        $this->assertOkResult($item);

        $result = $item['response']['result'] ?? null;
        if (!is_array($result)) {
            throw new DatabaseUnavailableException('Missing execute result payload.');
        }

        $cols = $result['cols'] ?? [];
        $rawRows = $result['rows'] ?? [];

        $colNames = [];
        foreach ($cols as $idx => $col) {
            $colNames[$idx] = is_string($col['name'] ?? null) ? $col['name'] : (string) $idx;
        }

        $rows = [];
        foreach ($rawRows as $rawRow) {
            if (!is_array($rawRow)) {
                continue;
            }
            $assoc = [];
            foreach ($rawRow as $idx => $cell) {
                $name = $colNames[$idx] ?? (string) $idx;
                $assoc[$name] = $this->decodeCell($cell);
            }
            $rows[] = $assoc;
        }

        $affected = (int) ($result['affected_row_count'] ?? 0);
        $lastInsertRaw = $result['last_insert_rowid'] ?? null;
        $lastInsertId = ($lastInsertRaw !== null && $lastInsertRaw !== '') ? (int) $lastInsertRaw : null;

        return new QueryResult($rows, $affected, $lastInsertId);
    }

    private function decodeCell(mixed $cell): mixed
    {
        if (!is_array($cell)) {
            return null;
        }

        return match ($cell['type'] ?? 'null') {
            'null' => null,
            'integer' => isset($cell['value']) ? (int) $cell['value'] : null,
            'float' => isset($cell['value']) ? (float) $cell['value'] : null,
            'text' => isset($cell['value']) ? (string) $cell['value'] : '',
            'blob' => isset($cell['base64']) ? base64_decode((string) $cell['base64'], true) : '',
            default => $cell['value'] ?? null,
        };
    }

    private function throwMappedSqlError(string $message): never
    {
        if (stripos($message, 'UNIQUE constraint failed') !== false) {
            throw new UniqueConstraintException($message);
        }

        if (stripos($message, 'SQLITE_BUSY') !== false || stripos($message, 'database is locked') !== false) {
            throw new DatabaseUnavailableException('Database is temporarily busy.');
        }

        throw new DatabaseException($message);
    }
}
