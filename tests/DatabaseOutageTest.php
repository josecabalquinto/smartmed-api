<?php

declare(strict_types=1);

namespace MedCount\Tests;

use MedCount\App;
use MedCount\Database\ConnectionInterface;
use MedCount\Database\DatabaseUnavailableException;
use MedCount\Database\QueryResult;
use MedCount\Database\TursoHttpConnection;

final class DatabaseOutageTest extends TestCase
{
    public function testDatabaseOutageReturns503WithoutLeakingSecrets(): void
    {
        $outageDb = new class () implements ConnectionInterface {
            public function query(string $sql, array $params = []): QueryResult
            {
                throw new DatabaseUnavailableException('Turso connection timed out with secret token abc123');
            }

            public function execute(string $sql, array $params = []): QueryResult
            {
                throw new DatabaseUnavailableException('Turso connection timed out');
            }

            public function transaction(callable $callback): mixed
            {
                throw new DatabaseUnavailableException('Turso connection timed out');
            }
        };

        $outageApp = new App($this->config, $outageDb, $this->clock);
        $res = $this->request('POST', '/api/v1/auth/login', [
            'username' => 'pharmacist',
            'password' => 'StrongPass!1234',
        ], ['X-Device-Key' => 'dk_test'], [], $outageApp);

        self::assertSame(503, $res['status']);
        self::assertSame('DATABASE_UNAVAILABLE', $res['body']['error']['code']);
        self::assertStringNotContainsString('abc123', $res['raw']);
    }

    public function testTursoHttpClientThrowsDatabaseUnavailableOnUnreachableEndpoint(): void
    {
        $turso = new TursoHttpConnection('http://127.0.0.1:1', 'secret-token', 1);

        $this->expectException(DatabaseUnavailableException::class);
        $turso->query('SELECT 1');
    }
}
