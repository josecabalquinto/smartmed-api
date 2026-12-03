<?php

declare(strict_types=1);

namespace MedCount\Tests;

final class CalibrationTest extends TestCase
{
    public function testNegativeAndFractionalCalibrationFactorsArePreserved(): void
    {
        $device = $this->createDevice();
        $user = $this->createUser();
        $token = $this->loginAndGetToken($device['key'], $user['username'], $user['password']);
        $headers = $this->authHeaders($device['key'], $token);

        $med = $this->request('POST', '/api/v1/medicines', ['code' => 'MED-CAL', 'name' => 'Aspirin'], $headers)['body']['data'];

        // Exact prompt example: (-414000 - (-402000)) / 10 = -1200
        $cal1 = $this->request('POST', "/api/v1/medicines/{$med['id']}/calibrations", [
            'request_id' => '11111111-1111-4111-8111-111111111111',
            'tare_raw' => -402000,
            'one_piece_raw' => -403200,
            'ten_pieces_raw' => -414000,
            'sample_quantity' => 10,
        ], $headers);
        self::assertSame(201, $cal1['status']);
        self::assertEquals(-1200.0, $cal1['body']['data']['units_per_piece']);

        $this->advanceSeconds(5);

        // Fractional negative factor: (-402015 - (-402000)) / 10 = -1.5
        $cal2 = $this->request('POST', "/api/v1/medicines/{$med['id']}/calibrations", [
            'request_id' => '22222222-2222-4222-8222-222222222222',
            'tare_raw' => -402000,
            'one_piece_raw' => -402001,
            'ten_pieces_raw' => -402015,
            'sample_quantity' => 10,
        ], $headers);
        self::assertSame(201, $cal2['status']);
        self::assertEquals(-1.5, $cal2['body']['data']['units_per_piece']);

        // Latest calibration returns cal2 without overwriting cal1
        $latest = $this->request('GET', "/api/v1/medicines/{$med['id']}/calibrations/latest", null, $headers);
        self::assertSame(200, $latest['status']);
        self::assertSame($cal2['body']['data']['id'], $latest['body']['data']['id']);
        self::assertEquals(-1.5, $latest['body']['data']['units_per_piece']);

        $totalRows = $this->db->query('SELECT COUNT(*) AS c FROM calibrations WHERE medicine_id = ?', [$med['id']])->first();
        self::assertSame(2, (int) $totalRows['c']);
    }

    public function testInvalidCalibrationSamplesAndSaturationRejected(): void
    {
        $device = $this->createDevice();
        $user = $this->createUser();
        $token = $this->loginAndGetToken($device['key'], $user['username'], $user['password']);
        $headers = $this->authHeaders($device['key'], $token);

        $med = $this->request('POST', '/api/v1/medicines', ['code' => 'MED-BAD', 'name' => 'Test'], $headers)['body']['data'];
        $url = "/api/v1/medicines/{$med['id']}/calibrations";

        // Saturation endpoint
        $sat = $this->request('POST', $url, [
            'request_id' => '11111111-1111-4111-8111-111111111101',
            'tare_raw' => -8388608,
            'one_piece_raw' => -403200,
            'ten_pieces_raw' => -414000,
            'sample_quantity' => 10,
        ], $headers);
        self::assertSame(422, $sat['status']);

        // Zero calibration factor
        $zero = $this->request('POST', $url, [
            'request_id' => '11111111-1111-4111-8111-111111111102',
            'tare_raw' => 1000,
            'one_piece_raw' => 1100,
            'ten_pieces_raw' => 1000,
            'sample_quantity' => 10,
        ], $headers);
        self::assertSame(422, $zero['status']);

        // Opposite directions
        $opp = $this->request('POST', $url, [
            'request_id' => '11111111-1111-4111-8111-111111111103',
            'tare_raw' => 1000,
            'one_piece_raw' => 1100,
            'ten_pieces_raw' => 500,
            'sample_quantity' => 10,
        ], $headers);
        self::assertSame(422, $opp['status']);

        // Ten-piece magnitude does not exceed one-piece magnitude
        $mag = $this->request('POST', $url, [
            'request_id' => '11111111-1111-4111-8111-111111111104',
            'tare_raw' => 1000,
            'one_piece_raw' => 1500,
            'ten_pieces_raw' => 1400,
            'sample_quantity' => 10,
        ], $headers);
        self::assertSame(422, $mag['status']);

        // sample_quantity != 10
        $qty = $this->request('POST', $url, [
            'request_id' => '11111111-1111-4111-8111-111111111105',
            'tare_raw' => 1000,
            'one_piece_raw' => 1100,
            'ten_pieces_raw' => 2000,
            'sample_quantity' => 5,
        ], $headers);
        self::assertSame(422, $qty['status']);

        // Caller-supplied units_per_piece rejected
        $upp = $this->request('POST', $url, [
            'request_id' => '11111111-1111-4111-8111-111111111106',
            'tare_raw' => 1000,
            'one_piece_raw' => 1100,
            'ten_pieces_raw' => 2000,
            'sample_quantity' => 10,
            'units_per_piece' => 100,
        ], $headers);
        self::assertSame(422, $upp['status']);
    }

    public function testCalibrationsAreScopedToDeviceAndRejectArchivedMedicine(): void
    {
        $deviceA = $this->createDevice('ESP-A');
        $deviceB = $this->createDevice('ESP-B');
        $user = $this->createUser();

        $tokenA = $this->loginAndGetToken($deviceA['key'], $user['username'], $user['password']);
        $tokenB = $this->loginAndGetToken($deviceB['key'], $user['username'], $user['password']);

        $med = $this->request('POST', '/api/v1/medicines', ['code' => 'MED-DEV', 'name' => 'Cetirizine'], $this->authHeaders($deviceA['key'], $tokenA))['body']['data'];

        $this->request('POST', "/api/v1/medicines/{$med['id']}/calibrations", [
            'request_id' => '33333333-3333-4333-8333-333333333333',
            'tare_raw' => -402000,
            'one_piece_raw' => -403200,
            'ten_pieces_raw' => -414000,
            'sample_quantity' => 10,
        ], $this->authHeaders($deviceA['key'], $tokenA));

        // Device B has no calibration yet -> 404 CALIBRATION_NOT_FOUND
        $latestB = $this->request('GET', "/api/v1/medicines/{$med['id']}/calibrations/latest", null, $this->authHeaders($deviceB['key'], $tokenB));
        self::assertSame(404, $latestB['status']);
        self::assertSame('CALIBRATION_NOT_FOUND', $latestB['body']['error']['code']);

        // Archive medicine -> new calibration rejected with 409 MEDICINE_ARCHIVED
        $this->request('PATCH', "/api/v1/medicines/{$med['id']}", ['is_active' => false], $this->authHeaders($deviceA['key'], $tokenA));
        $archivedCal = $this->request('POST', "/api/v1/medicines/{$med['id']}/calibrations", [
            'request_id' => '44444444-4444-4444-8444-444444444444',
            'tare_raw' => -402000,
            'one_piece_raw' => -403200,
            'ten_pieces_raw' => -414000,
            'sample_quantity' => 10,
        ], $this->authHeaders($deviceB['key'], $tokenB));
        self::assertSame(409, $archivedCal['status']);
        self::assertSame('MEDICINE_ARCHIVED', $archivedCal['body']['error']['code']);
    }
}
