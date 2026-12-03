<?php

declare(strict_types=1);

namespace MedCount\Tests\Integration;

use MedCount\App;
use MedCount\Clock;
use MedCount\Config;
use MedCount\Database\Migrator;
use MedCount\Database\TursoHttpConnection;
use MedCount\Env;
use MedCount\Http\Request;
use MedCount\Security\Crypto;
use PHPUnit\Framework\TestCase;

/**
 * Opt-in integration tests against an isolated Turso database.
 * Runs only when TURSO_TEST_DATABASE_URL and TURSO_TEST_AUTH_TOKEN are set.
 */
final class TursoIntegrationTest extends TestCase
{
    private ?TursoHttpConnection $db = null;

    protected function setUp(): void
    {
        parent::setUp();

        $root = dirname(__DIR__, 2);
        Env::loadFile($root . '/.env');

        $url = trim((string) Env::get('TURSO_TEST_DATABASE_URL', ''));
        $token = trim((string) Env::get('TURSO_TEST_AUTH_TOKEN', ''));

        if ($url === '' || $token === '') {
            self::markTestSkipped('Set TURSO_TEST_DATABASE_URL and TURSO_TEST_AUTH_TOKEN to run live Turso integration tests.');
        }

        $this->db = new TursoHttpConnection($url, $token, 5);
    }

    public function testTursoTransactionsIdempotencyAndConflictHandling(): void
    {
        $db = $this->db;
        self::assertNotNull($db);

        $clock = new Clock();
        $migrator = new Migrator($db, dirname(__DIR__, 2) . '/migrations', $clock);
        $migrator->migrate();

        $pepper = 'integration-test-pepper';
        $crypto = new Crypto($pepper);
        $config = new Config(
            appEnv: 'testing',
            debug: false,
            tursoDatabaseUrl: (string) Env::get('TURSO_TEST_DATABASE_URL', ''),
            tursoAuthToken: (string) Env::get('TURSO_TEST_AUTH_TOKEN', ''),
            tursoTimeoutSeconds: 5,
            authPepper: $pepper,
            sessionTtlSeconds: 3600,
            loginRateLimitMaxAttempts: 5,
            loginRateLimitDeviceMaxAttempts: 20,
            loginRateLimitWindowSeconds: 900,
            maxRequestBodyBytes: 65536,
        );
        $app = new App($config, $db, $clock);

        $suffix = bin2hex(random_bytes(4));
        $deviceKey = Crypto::generateOpaqueToken('dk_');
        $now = $clock->nowIso();

        $db->execute(
            'INSERT INTO devices (name, key_hash, is_active, last_seen_at, created_at, updated_at) VALUES (?, ?, 1, NULL, ?, ?)',
            ["IntTest-Device-{$suffix}", $crypto->hashSecret($deviceKey), $now, $now]
        );
        $db->execute(
            'INSERT INTO users (name, username, password_hash, is_active, created_at, updated_at) VALUES (?, ?, ?, 1, ?, ?)',
            ['Int Tester', "intuser_{$suffix}", password_hash('IntegrationPass!1', PASSWORD_DEFAULT), $now, $now]
        );

        $login = $app->handle(new Request(
            'POST',
            '/api/v1/auth/login',
            [],
            ['X-Device-Key' => $deviceKey, 'Content-Type' => 'application/json'],
            json_encode(['username' => "intuser_{$suffix}", 'password' => 'IntegrationPass!1'], JSON_THROW_ON_ERROR)
        ));
        self::assertSame(200, $login->statusCode);
        $token = json_decode($login->body, true)['data']['token'];
        $authHeaders = [
            'X-Device-Key' => $deviceKey,
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
        ];

        $medRes = $app->handle(new Request(
            'POST',
            '/api/v1/medicines',
            [],
            $authHeaders,
            json_encode(['code' => "INT-{$suffix}", 'name' => "Integration Med {$suffix}"], JSON_THROW_ON_ERROR)
        ));
        self::assertSame(201, $medRes->statusCode);
        $medId = json_decode($medRes->body, true)['data']['id'];

        $calRes = $app->handle(new Request(
            'POST',
            "/api/v1/medicines/{$medId}/calibrations",
            [],
            $authHeaders,
            json_encode([
                'request_id' => sprintf('11111111-1111-4111-8111-%012s', substr(bin2hex(random_bytes(6)), 0, 12)),
                'tare_raw' => -402000,
                'one_piece_raw' => -403200,
                'ten_pieces_raw' => -414000,
                'sample_quantity' => 10,
            ], JSON_THROW_ON_ERROR)
        ));
        self::assertSame(201, $calRes->statusCode);
        $calId = json_decode($calRes->body, true)['data']['id'];

        $countReqId = sprintf('22222222-2222-4222-8222-%012s', substr(bin2hex(random_bytes(6)), 0, 12));
        $countBody = json_encode([
            'request_id' => $countReqId,
            'medicine_id' => $medId,
            'calibration_id' => $calId,
            'tare_raw' => -402500,
            'reading_raw' => -522500,
            'expected_inventory_version' => 0,
        ], JSON_THROW_ON_ERROR);

        $c1 = $app->handle(new Request('POST', '/api/v1/inventory/counts', [], $authHeaders, $countBody));
        self::assertSame(201, $c1->statusCode);

        $cReplay = $app->handle(new Request('POST', '/api/v1/inventory/counts', [], $authHeaders, $countBody));
        self::assertSame(200, $cReplay->statusCode);
        self::assertSame($c1->body, $cReplay->body);

        $staleRes = $app->handle(new Request(
            'POST',
            '/api/v1/inventory/counts',
            [],
            $authHeaders,
            json_encode([
                'request_id' => sprintf('33333333-3333-4333-8333-%012s', substr(bin2hex(random_bytes(6)), 0, 12)),
                'medicine_id' => $medId,
                'calibration_id' => $calId,
                'tare_raw' => -402500,
                'reading_raw' => -500000,
                'expected_inventory_version' => 0,
            ], JSON_THROW_ON_ERROR)
        ));
        self::assertSame(409, $staleRes->statusCode);
        self::assertSame('INVENTORY_VERSION_CONFLICT', json_decode($staleRes->body, true)['error']['code']);
    }
}
