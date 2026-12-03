<?php

declare(strict_types=1);

namespace MedCount\Tests;

final class MedicineTest extends TestCase
{
    public function testCreateMedicineStartsWithUnknownInventoryDistinctFromZero(): void
    {
        $device = $this->createDevice();
        $user = $this->createUser();
        $token = $this->loginAndGetToken($device['key'], $user['username'], $user['password']);

        $create = $this->request('POST', '/api/v1/medicines', [
            'code' => 'MED-001',
            'name' => 'Paracetamol',
            'strength' => '500 mg',
            'form' => 'Tablet',
            'low_stock_threshold' => 20,
        ], $this->authHeaders($device['key'], $token));

        self::assertSame(201, $create['status']);
        $med = $create['body']['data'];
        self::assertSame('MED-001', $med['code']);
        self::assertNull($med['quantity']);
        self::assertSame(0, $med['inventory_version']);
        self::assertNull($med['low_stock']);
        self::assertTrue($med['is_active']);

        // GET /medicines/{id} returns latest_calibration: null
        $detail = $this->request('GET', "/api/v1/medicines/{$med['id']}", null, $this->authHeaders($device['key'], $token));
        self::assertSame(200, $detail['status']);
        self::assertNull($detail['body']['data']['quantity']);
        self::assertNull($detail['body']['data']['latest_calibration']);

        // Listing also preserves null quantity & low_stock: null
        $list = $this->request('GET', '/api/v1/medicines', null, $this->authHeaders($device['key'], $token));
        self::assertSame(200, $list['status']);
        self::assertCount(1, $list['body']['data']);
        self::assertNull($list['body']['data'][0]['quantity']);
        self::assertNull($list['body']['data'][0]['low_stock']);
    }

    public function testDuplicateMedicineCodeAndValidation(): void
    {
        $device = $this->createDevice();
        $user = $this->createUser();
        $token = $this->loginAndGetToken($device['key'], $user['username'], $user['password']);
        $headers = $this->authHeaders($device['key'], $token);

        $first = $this->request('POST', '/api/v1/medicines', [
            'code' => 'MED-DUP',
            'name' => 'Ibuprofen',
        ], $headers);
        self::assertSame(201, $first['status']);

        $dup = $this->request('POST', '/api/v1/medicines', [
            'code' => 'MED-DUP',
            'name' => 'Ibuprofen 2',
        ], $headers);
        self::assertSame(409, $dup['status']);
        self::assertSame('DUPLICATE_MEDICINE_CODE', $dup['body']['error']['code']);

        // Validation errors and unsupported field rejection
        $bad = $this->request('POST', '/api/v1/medicines', [
            'code' => '',
            'name' => 'Test',
            'quantity' => 50,
        ], $headers);
        self::assertSame(422, $bad['status']);
        self::assertSame('VALIDATION_ERROR', $bad['body']['error']['code']);
        self::assertArrayHasKey('code', $bad['body']['error']['fields']);
        self::assertArrayHasKey('quantity', $bad['body']['error']['fields']);
    }

    public function testPatchRejectsQuantityUpdatesAndSupportsArchivingAndFiltering(): void
    {
        $device = $this->createDevice();
        $user = $this->createUser();
        $token = $this->loginAndGetToken($device['key'], $user['username'], $user['password']);
        $headers = $this->authHeaders($device['key'], $token);

        $m1 = $this->request('POST', '/api/v1/medicines', ['code' => 'A-1', 'name' => 'Amoxicillin'], $headers)['body']['data'];
        $m2 = $this->request('POST', '/api/v1/medicines', ['code' => 'B-2', 'name' => 'Cetirizine'], $headers)['body']['data'];

        // Reject quantity in PATCH
        $patchQty = $this->request('PATCH', "/api/v1/medicines/{$m1['id']}", ['quantity' => 99], $headers);
        self::assertSame(422, $patchQty['status']);

        // Archive m1
        $archive = $this->request('PATCH', "/api/v1/medicines/{$m1['id']}", [
            'is_active' => false,
            'low_stock_threshold' => 15,
        ], $headers);
        self::assertSame(200, $archive['status']);
        self::assertFalse($archive['body']['data']['is_active']);
        self::assertSame(15, $archive['body']['data']['low_stock_threshold']);

        // Default list excludes archived
        $activeList = $this->request('GET', '/api/v1/medicines', null, $headers);
        self::assertCount(1, $activeList['body']['data']);
        self::assertSame($m2['id'], $activeList['body']['data'][0]['id']);

        // Explicit archived=true returns archived only
        $archivedList = $this->request('GET', '/api/v1/medicines', null, $headers, ['archived' => 'true']);
        self::assertCount(1, $archivedList['body']['data']);
        self::assertSame($m1['id'], $archivedList['body']['data'][0]['id']);

        // Search q and per_page cap at 100
        $search = $this->request('GET', '/api/v1/medicines', null, $headers, [
            'archived' => 'all',
            'q' => 'amox',
            'per_page' => '500',
        ]);
        self::assertSame(200, $search['status']);
        self::assertSame(100, $search['body']['meta']['per_page']);
        self::assertCount(1, $search['body']['data']);
        self::assertSame('A-1', $search['body']['data'][0]['code']);
    }
}
