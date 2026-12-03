<?php

declare(strict_types=1);

namespace MedCount\Tests;

use DateTimeImmutable;
use DateTimeZone;
use MedCount\App;
use MedCount\Clock;
use MedCount\Config;
use MedCount\Database\ConnectionInterface;
use MedCount\Database\Migrator;
use MedCount\Http\Request;
use MedCount\Security\Crypto;
use MedCount\Tests\Support\SqlitePdoConnection;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected SqlitePdoConnection $db;
    protected Clock $clock;
    protected Config $config;
    protected Crypto $crypto;
    protected App $app;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new SqlitePdoConnection('sqlite::memory:');
        $this->clock = new Clock(new DateTimeImmutable('2026-12-03T12:00:00Z', new DateTimeZone('UTC')));
        $this->config = new Config(
            appEnv: 'testing',
            debug: false,
            tursoDatabaseUrl: 'https://unused-in-unit-tests.example.invalid',
            tursoAuthToken: '',
            tursoTimeoutSeconds: 5,
            authPepper: 'test-pepper-secret-0123456789abcdef',
            sessionTtlSeconds: 3600,
            loginRateLimitMaxAttempts: 5,
            loginRateLimitDeviceMaxAttempts: 20,
            loginRateLimitWindowSeconds: 900,
            maxRequestBodyBytes: 65536,
        );
        $this->crypto = new Crypto($this->config->authPepper);

        $migrator = new Migrator($this->db, dirname(__DIR__) . '/migrations', $this->clock);
        $migrator->migrate();

        $this->app = new App($this->config, $this->db, $this->clock);
    }

    protected function createDevice(string $name = 'ESP32-01', bool $active = true): array
    {
        $plaintextKey = Crypto::generateOpaqueToken('dk_');
        $keyHash = $this->crypto->hashSecret($plaintextKey);
        $now = $this->clock->nowIso();

        $res = $this->db->execute(
            'INSERT INTO devices (name, key_hash, is_active, last_seen_at, created_at, updated_at)
             VALUES (?, ?, ?, NULL, ?, ?)',
            [$name, $keyHash, $active ? 1 : 0, $now, $now]
        );

        return [
            'id' => (int) $res->lastInsertId,
            'name' => $name,
            'key' => $plaintextKey,
        ];
    }

    protected function createUser(
        string $name = 'Pharmacist',
        string $username = 'pharmacist',
        string $password = 'StrongPass!1234',
        bool $active = true,
    ): array {
        $now = $this->clock->nowIso();
        $hash = password_hash($password, PASSWORD_DEFAULT);

        $res = $this->db->execute(
            'INSERT INTO users (name, username, password_hash, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$name, $username, $hash, $active ? 1 : 0, $now, $now]
        );

        return [
            'id' => (int) $res->lastInsertId,
            'name' => $name,
            'username' => $username,
            'password' => $password,
        ];
    }

    /**
     * @param array<string, mixed>|null $jsonBody
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, body: array<string, mixed>|null, headers: array<string, string>, raw: string}
     */
    protected function request(
        string $method,
        string $path,
        ?array $jsonBody = null,
        array $headers = [],
        array $query = [],
        ?App $app = null,
    ): array {
        $rawBody = '';
        if ($jsonBody !== null) {
            $rawBody = json_encode($jsonBody, JSON_THROW_ON_ERROR);
            $headers['Content-Type'] ??= 'application/json';
        }

        $req = new Request($method, $path, $query, $headers, $rawBody);
        $res = ($app ?? $this->app)->handle($req);

        $decoded = $res->body !== '' ? json_decode($res->body, true) : null;

        return [
            'status' => $res->statusCode,
            'body' => is_array($decoded) ? $decoded : null,
            'headers' => $res->headers,
            'raw' => $res->body,
        ];
    }

    protected function loginAndGetToken(string $deviceKey, string $username, string $password): string
    {
        $res = $this->request(
            'POST',
            '/api/v1/auth/login',
            ['username' => $username, 'password' => $password],
            ['X-Device-Key' => $deviceKey]
        );
        self::assertSame(200, $res['status']);
        return (string) $res['body']['data']['token'];
    }

    protected function authHeaders(string $deviceKey, string $token): array
    {
        return [
            'X-Device-Key' => $deviceKey,
            'Authorization' => 'Bearer ' . $token,
        ];
    }

    protected function advanceSeconds(int $seconds): void
    {
        $this->clock->setFixedNow($this->clock->now()->modify("+{$seconds} seconds"));
    }
}
