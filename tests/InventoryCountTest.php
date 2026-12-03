<?php

declare(strict_types=1);

namespace MedCount\Tests;

use MedCount\App;
use MedCount\Database\ConnectionInterface;
use MedCount\Database\DatabaseException;
use MedCount\Database\QueryResult;
use MedCount\Database\UniqueConstraintException;

final class InventoryCountTest extends TestCase
{
    public function testCountCalculationUsesFreshTareRoundingReplacementAndZeroVsUnknown(): void
    {
        $device = $this->createDevice('ESP32-Main');
        $user = $this->createUser('Pharmacist One', 'pharm1', 'StrongPass!1234');
        $token = $this->loginAndGetToken($device['key'], 'pharm1', 'StrongPass!1234');
        $headers = $this->authHeaders($device['key'], $token);

        $med = $this->request('POST', '/api/v1/medicines', [
            'code' => 'MED-001',
            'name' => 'Paracetamol',
            'low_stock_threshold' => 10,
        ], $headers)['body']['data'];

        // Historical calibration tare is -402000, units_per_piece = -1200
        $cal = $this->request('POST', "/api/v1/medicines/{$med['id']}/calibrations", [
            'request_id' => '11111111-1111-4111-8111-111111111111',
            'tare_raw' => -402000,
            'one_piece_raw' => -403200,
            'ten_pieces_raw' => -414000,
            'sample_quantity' => 10,
        ], $headers)['body']['data'];

        // First count uses fresh tare -402500 and reading -522500 -> (-522500 - (-402500)) / -1200 = 100
        // If historical tare (-402000) had been used, result would have been 100.41 -> 100, so let's also test shifted tare!
        // With fresh tare -405000 and reading -525000 -> (-120000)/-1200 = 100; historical tare would give 102.5 -> 103!
        $count1 = $this->request('POST', '/api/v1/inventory/counts', [
            'request_id' => '22222222-2222-4222-8222-222222222221',
            'medicine_id' => $med['id'],
            'calibration_id' => $cal['id'],
            'tare_raw' => -405000,
            'reading_raw' => -525000,
            'expected_inventory_version' => 0,
        ], $headers);

        self::assertSame(201, $count1['status']);
        self::assertNull($count1['body']['data']['previous_quantity']);
        self::assertSame(100, $count1['body']['data']['quantity']);
        self::assertNull($count1['body']['data']['difference']);
        self::assertSame(1, $count1['body']['data']['inventory_version']);

        // Second count tests half-up rounding: (-405000 - 3000) = -408000 => (-3000)/-1200 = 2.5 -> rounds to 3
        // And stock replacement (100 -> 3, difference = -97)
        $this->advanceSeconds(5);
        $count2 = $this->request('POST', '/api/v1/inventory/counts', [
            'request_id' => '22222222-2222-4222-8222-222222222222',
            'medicine_id' => $med['id'],
            'calibration_id' => $cal['id'],
            'tare_raw' => -405000,
            'reading_raw' => -408000,
            'expected_inventory_version' => 1,
        ], $headers);
        self::assertSame(201, $count2['status']);
        self::assertSame(100, $count2['body']['data']['previous_quantity']);
        self::assertSame(3, $count2['body']['data']['quantity']);
        self::assertSame(-97, $count2['body']['data']['difference']);
        self::assertSame(2, $count2['body']['data']['inventory_version']);

        // Confirmed zero is distinct from unknown (low_stock becomes true when threshold=10, quantity=0)
        $this->advanceSeconds(5);
        $countZero = $this->request('POST', '/api/v1/inventory/counts', [
            'request_id' => '22222222-2222-4222-8222-222222222223',
            'medicine_id' => $med['id'],
            'calibration_id' => $cal['id'],
            'tare_raw' => -405000,
            'reading_raw' => -405000,
            'expected_inventory_version' => 2,
        ], $headers);
        self::assertSame(201, $countZero['status']);
        self::assertSame(0, $countZero['body']['data']['quantity']);
        self::assertSame(-3, $countZero['body']['data']['difference']);

        $detail = $this->request('GET', "/api/v1/medicines/{$med['id']}", null, $headers)['body']['data'];
        self::assertSame(0, $detail['quantity']);
        self::assertTrue($detail['low_stock']);

        // Negative unrounded count (-0.01) must be rejected rather than turned into 0
        $neg = $this->request('POST', '/api/v1/inventory/counts', [
            'request_id' => '22222222-2222-4222-8222-222222222224',
            'medicine_id' => $med['id'],
            'calibration_id' => $cal['id'],
            'tare_raw' => -405000,
            'reading_raw' => -404988, // (+12) / -1200 = -0.01
            'expected_inventory_version' => 3,
        ], $headers);
        self::assertSame(422, $neg['status']);
        self::assertSame('NEGATIVE_COUNT_READING', $neg['body']['error']['code']);

        // History is newest first
        $history = $this->request('GET', '/api/v1/inventory/counts', null, $headers, ['medicine_id' => (string) $med['id']]);
        self::assertSame(200, $history['status']);
        self::assertCount(3, $history['body']['data']);
        self::assertSame(0, $history['body']['data'][0]['quantity']);
        self::assertSame(3, $history['body']['data'][1]['quantity']);
        self::assertSame(100, $history['body']['data'][2]['quantity']);
    }

    public function testCalibrationDeviceAndMedicineMismatchRejected(): void
    {
        $deviceA = $this->createDevice('ESP-A');
        $deviceB = $this->createDevice('ESP-B');
        $user = $this->createUser();
        $tokenA = $this->loginAndGetToken($deviceA['key'], $user['username'], $user['password']);
        $tokenB = $this->loginAndGetToken($deviceB['key'], $user['username'], $user['password']);

        $med1 = $this->request('POST', '/api/v1/medicines', ['code' => 'M1', 'name' => 'Med 1'], $this->authHeaders($deviceA['key'], $tokenA))['body']['data'];
        $med2 = $this->request('POST', '/api/v1/medicines', ['code' => 'M2', 'name' => 'Med 2'], $this->authHeaders($deviceA['key'], $tokenA))['body']['data'];

        $cal1 = $this->request('POST', "/api/v1/medicines/{$med1['id']}/calibrations", [
            'request_id' => '11111111-1111-4111-8111-111111111111',
            'tare_raw' => -402000,
            'one_piece_raw' => -403200,
            'ten_pieces_raw' => -414000,
            'sample_quantity' => 10,
        ], $this->authHeaders($deviceA['key'], $tokenA))['body']['data'];

        // Device B cannot use Device A's calibration
        $wrongDevice = $this->request('POST', '/api/v1/inventory/counts', [
            'request_id' => '22222222-2222-4222-8222-222222222221',
            'medicine_id' => $med1['id'],
            'calibration_id' => $cal1['id'],
            'tare_raw' => -402000,
            'reading_raw' => -414000,
            'expected_inventory_version' => 0,
        ], $this->authHeaders($deviceB['key'], $tokenB));
        self::assertSame(422, $wrongDevice['status']);
        self::assertSame('CALIBRATION_MISMATCH', $wrongDevice['body']['error']['code']);

        // Device A cannot apply med1 calibration to med2
        $wrongMed = $this->request('POST', '/api/v1/inventory/counts', [
            'request_id' => '22222222-2222-4222-8222-222222222222',
            'medicine_id' => $med2['id'],
            'calibration_id' => $cal1['id'],
            'tare_raw' => -402000,
            'reading_raw' => -414000,
            'expected_inventory_version' => 0,
        ], $this->authHeaders($deviceA['key'], $tokenA));
        self::assertSame(422, $wrongMed['status']);
        self::assertSame('CALIBRATION_MISMATCH', $wrongMed['body']['error']['code']);
    }

    public function testIdempotentRetriesConflictingPayloadsUserIsolationAndVersionConflicts(): void
    {
        $device = $this->createDevice();
        $user1 = $this->createUser('User 1', 'user1', 'StrongPass!1234');
        $user2 = $this->createUser('User 2', 'user2', 'StrongPass!1234');
        $token1 = $this->loginAndGetToken($device['key'], 'user1', 'StrongPass!1234');
        $token2 = $this->loginAndGetToken($device['key'], 'user2', 'StrongPass!1234');
        $h1 = $this->authHeaders($device['key'], $token1);
        $h2 = $this->authHeaders($device['key'], $token2);

        $med = $this->request('POST', '/api/v1/medicines', ['code' => 'MED-IDEM', 'name' => 'Amoxicillin'], $h1)['body']['data'];
        $cal = $this->request('POST', "/api/v1/medicines/{$med['id']}/calibrations", [
            'request_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'tare_raw' => 0,
            'one_piece_raw' => 100,
            'ten_pieces_raw' => 1000,
            'sample_quantity' => 10,
        ], $h1)['body']['data'];

        $payload1 = [
            'request_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            'medicine_id' => $med['id'],
            'calibration_id' => $cal['id'],
            'tare_raw' => 0,
            'reading_raw' => 5000,
            'expected_inventory_version' => 0,
        ];
        $save1 = $this->request('POST', '/api/v1/inventory/counts', $payload1, $h1);
        self::assertSame(201, $save1['status']);
        self::assertSame(50, $save1['body']['data']['quantity']);

        // Newer count advances inventory_version to 2
        $save2 = $this->request('POST', '/api/v1/inventory/counts', [
            'request_id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
            'medicine_id' => $med['id'],
            'calibration_id' => $cal['id'],
            'tare_raw' => 0,
            'reading_raw' => 6000,
            'expected_inventory_version' => 1,
        ], $h1);
        self::assertSame(201, $save2['status']);
        self::assertSame(2, $save2['body']['data']['inventory_version']);

        // Retry of payload1 succeeds with 200 and original result EVEN THOUGH version is now 2
        $retry1 = $this->request('POST', '/api/v1/inventory/counts', $payload1, $h1);
        self::assertSame(200, $retry1['status']);
        self::assertSame($save1['body']['data'], $retry1['body']['data']);

        // Conflicting payload with same request_id -> 409 IDEMPOTENCY_CONFLICT
        $conflict = $this->request('POST', '/api/v1/inventory/counts', array_merge($payload1, ['reading_raw' => 5500]), $h1);
        self::assertSame(409, $conflict['status']);
        self::assertSame('IDEMPOTENCY_CONFLICT', $conflict['body']['error']['code']);

        // Another user replaying user1's request_id -> 403 FORBIDDEN (does not disclose result)
        $otherUser = $this->request('POST', '/api/v1/inventory/counts', $payload1, $h2);
        self::assertSame(403, $otherUser['status']);
        self::assertSame('FORBIDDEN', $otherUser['body']['error']['code']);

        // Outdated expected_inventory_version with a NEW request_id -> 409 INVENTORY_VERSION_CONFLICT
        $stale = $this->request('POST', '/api/v1/inventory/counts', [
            'request_id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
            'medicine_id' => $med['id'],
            'calibration_id' => $cal['id'],
            'tare_raw' => 0,
            'reading_raw' => 7000,
            'expected_inventory_version' => 1,
        ], $h1);
        self::assertSame(409, $stale['status']);
        self::assertSame('INVENTORY_VERSION_CONFLICT', $stale['body']['error']['code']);
        self::assertSame(60, $stale['body']['error']['details']['current_quantity']);
        self::assertSame(2, $stale['body']['error']['details']['current_version']);
    }

    public function testConcurrentDuplicateSaveAndTransactionRollbackLeaveNoPartialChanges(): void
    {
        $device = $this->createDevice();
        $user = $this->createUser();
        $token = $this->loginAndGetToken($device['key'], $user['username'], $user['password']);
        $headers = $this->authHeaders($device['key'], $token);

        $med = $this->request('POST', '/api/v1/medicines', ['code' => 'MED-RACE', 'name' => 'Losartan'], $headers)['body']['data'];
        $cal = $this->request('POST', "/api/v1/medicines/{$med['id']}/calibrations", [
            'request_id' => '11111111-1111-4111-8111-111111111111',
            'tare_raw' => 0,
            'one_piece_raw' => 100,
            'ten_pieces_raw' => 1000,
            'sample_quantity' => 10,
        ], $headers)['body']['data'];

        // 1) Simulate a failure during UPDATE inventory_balances AFTER INSERT inventory_counts inside tx -> rollback!
        $failingUpdateDb = new class ($this->db) implements ConnectionInterface {
            public function __construct(private ConnectionInterface $inner)
            {
            }

            public function query(string $sql, array $params = []): QueryResult
            {
                return $this->inner->query($sql, $params);
            }

            public function execute(string $sql, array $params = []): QueryResult
            {
                if (str_contains($sql, 'UPDATE inventory_balances')) {
                    throw new DatabaseException('Simulated mid-transaction failure');
                }
                return $this->inner->execute($sql, $params);
            }

            public function transaction(callable $callback): mixed
            {
                return $this->inner->transaction(fn (ConnectionInterface $tx) => $callback($this));
            }
        };

        $failingApp = new App($this->config, $failingUpdateDb, $this->clock);
        $failed = $this->request('POST', '/api/v1/inventory/counts', [
            'request_id' => '22222222-2222-4222-8222-222222222221',
            'medicine_id' => $med['id'],
            'calibration_id' => $cal['id'],
            'tare_raw' => 0,
            'reading_raw' => 3000,
            'expected_inventory_version' => 0,
        ], $headers, [], $failingApp);

        self::assertSame(500, $failed['status']);
        // Verify zero rows in inventory_counts and inventory_balances still at NULL / version 0
        $countsRow = $this->db->query('SELECT COUNT(*) AS c FROM inventory_counts WHERE medicine_id = ?', [$med['id']])->first();
        $balRow = $this->db->query('SELECT quantity, version FROM inventory_balances WHERE medicine_id = ?', [$med['id']])->first();
        self::assertSame(0, (int) $countsRow['c']);
        self::assertNull($balRow['quantity']);
        self::assertSame(0, (int) $balRow['version']);

        // 2a) Simulate concurrent duplicate save where both requests pass pre-tx idempotency check,
        //     then inside BEGIN IMMEDIATE the second request sees the winner's committed row and returns 200.
        $payload = [
            'request_id' => '22222222-2222-4222-8222-222222222222',
            'medicine_id' => $med['id'],
            'calibration_id' => $cal['id'],
            'tare_raw' => 0,
            'reading_raw' => 4000,
            'expected_inventory_version' => 0,
        ];
        $winner = $this->request('POST', '/api/v1/inventory/counts', $payload, $headers);
        self::assertSame(201, $winner['status']);

        $racePreTxDb = new class ($this->db) implements ConnectionInterface {
            private int $idempotencyChecks = 0;

            public function __construct(private ConnectionInterface $inner)
            {
            }

            public function query(string $sql, array $params = []): QueryResult
            {
                if (str_contains($sql, 'FROM inventory_counts') && str_contains($sql, 'WHERE device_id = ? AND request_id = ?')) {
                    $this->idempotencyChecks++;
                    // Miss only on the pre-tx read; inside BEGIN IMMEDIATE the committed winner row is visible.
                    if ($this->idempotencyChecks === 1) {
                        return new QueryResult([], 0, null);
                    }
                }
                return $this->inner->query($sql, $params);
            }

            public function execute(string $sql, array $params = []): QueryResult
            {
                return $this->inner->execute($sql, $params);
            }

            public function transaction(callable $callback): mixed
            {
                return $this->inner->transaction(fn (ConnectionInterface $tx) => $callback($this));
            }
        };

        $raceApp = new App($this->config, $racePreTxDb, $this->clock);
        $loser = $this->request('POST', '/api/v1/inventory/counts', $payload, $headers, [], $raceApp);
        self::assertSame(200, $loser['status']);
        self::assertSame($winner['body']['data'], $loser['body']['data']);

        // 2b) Also test the UniqueConstraintException recovery branch on INSERT INTO inventory_counts
        $uniqueRaceDb = new class ($this->db) implements ConnectionInterface {
            private int $idempotencyChecks = 0;

            public function __construct(private ConnectionInterface $inner)
            {
            }

            public function query(string $sql, array $params = []): QueryResult
            {
                if (str_contains($sql, 'FROM inventory_counts') && str_contains($sql, 'WHERE device_id = ? AND request_id = ?')) {
                    $this->idempotencyChecks++;
                    if ($this->idempotencyChecks <= 2) {
                        return new QueryResult([], 0, null);
                    }
                }
                if (str_contains($sql, 'SELECT quantity, version FROM inventory_balances')) {
                    return new QueryResult([['quantity' => null, 'version' => 0]], 0, null);
                }
                return $this->inner->query($sql, $params);
            }

            public function execute(string $sql, array $params = []): QueryResult
            {
                if (str_contains($sql, 'INSERT INTO inventory_counts')) {
                    throw new UniqueConstraintException('UNIQUE constraint failed: inventory_counts.device_id, inventory_counts.request_id');
                }
                return $this->inner->execute($sql, $params);
            }

            public function transaction(callable $callback): mixed
            {
                return $this->inner->transaction(fn (ConnectionInterface $tx) => $callback($this));
            }
        };

        $uniqueRaceApp = new App($this->config, $uniqueRaceDb, $this->clock);
        $loser2 = $this->request('POST', '/api/v1/inventory/counts', $payload, $headers, [], $uniqueRaceApp);
        self::assertSame(200, $loser2['status']);
        self::assertSame($winner['body']['data'], $loser2['body']['data']);

        // Confirm stock version is still 1 (not 2) and only 1 history row exists
        $balAfter = $this->db->query('SELECT quantity, version FROM inventory_balances WHERE medicine_id = ?', [$med['id']])->first();
        $cntAfter = $this->db->query('SELECT COUNT(*) AS c FROM inventory_counts WHERE medicine_id = ?', [$med['id']])->first();
        self::assertSame(40, (int) $balAfter['quantity']);
        self::assertSame(1, (int) $balAfter['version']);
        self::assertSame(1, (int) $cntAfter['c']);

        // 3) Simulate a competing stock update between initial balance read and conditional UPDATE
        $competingDb = new class ($this->db) implements ConnectionInterface {
            private bool $bumped = false;

            public function __construct(private ConnectionInterface $inner)
            {
            }

            public function query(string $sql, array $params = []): QueryResult
            {
                $res = $this->inner->query($sql, $params);
                if (!$this->bumped && str_contains($sql, 'SELECT quantity, version FROM inventory_balances')) {
                    $this->bumped = true;
                    // Simulate another writer incrementing version before conditional UPDATE executes
                    $this->inner->execute('UPDATE inventory_balances SET quantity = 99, version = 2 WHERE medicine_id = ?', [$params[0]]);
                }
                return $res;
            }

            public function execute(string $sql, array $params = []): QueryResult
            {
                return $this->inner->execute($sql, $params);
            }

            public function transaction(callable $callback): mixed
            {
                return $this->inner->transaction(fn (ConnectionInterface $tx) => $callback($this));
            }
        };

        $competingApp = new App($this->config, $competingDb, $this->clock);
        $conflict = $this->request('POST', '/api/v1/inventory/counts', [
            'request_id' => '33333333-3333-4333-8333-333333333333',
            'medicine_id' => $med['id'],
            'calibration_id' => $cal['id'],
            'tare_raw' => 0,
            'reading_raw' => 8000,
            'expected_inventory_version' => 1,
        ], $headers, [], $competingApp);

        self::assertSame(409, $conflict['status']);
        self::assertSame('INVENTORY_VERSION_CONFLICT', $conflict['body']['error']['code']);
        self::assertSame(99, $conflict['body']['error']['details']['current_quantity']);
        self::assertSame(2, $conflict['body']['error']['details']['current_version']);

        // Ensure the rolled-back INSERT did not leave an orphaned count row
        $cntFinal = $this->db->query('SELECT COUNT(*) AS c FROM inventory_counts WHERE request_id = ?', ['33333333-3333-4333-8333-333333333333'])->first();
        self::assertSame(0, (int) $cntFinal['c']);
    }
}
