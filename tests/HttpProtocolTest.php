<?php

declare(strict_types=1);

namespace MedCount\Tests;

use MedCount\Http\Request;

final class HttpProtocolTest extends TestCase
{
    public function testMalformedJsonUnsupportedMediaTypeMethodNotAllowedAndNotFound(): void
    {
        $device = $this->createDevice();
        $user = $this->createUser();
        $token = $this->loginAndGetToken($device['key'], $user['username'], $user['password']);

        // 415 Unsupported Media Type
        $wrongType = $this->app->handle(new Request(
            'POST',
            '/api/v1/medicines',
            [],
            [
                'X-Device-Key' => $device['key'],
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'text/plain',
            ],
            '{"code":"X","name":"Y"}'
        ));
        self::assertSame(415, $wrongType->statusCode);
        self::assertSame('UNSUPPORTED_MEDIA_TYPE', json_decode($wrongType->body, true)['error']['code']);

        // 400 Malformed JSON
        $badJson = $this->app->handle(new Request(
            'POST',
            '/api/v1/medicines',
            [],
            [
                'X-Device-Key' => $device['key'],
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
            ],
            '{bad json'
        ));
        self::assertSame(400, $badJson->statusCode);
        self::assertSame('MALFORMED_JSON', json_decode($badJson->body, true)['error']['code']);

        // 405 Method Not Allowed with Allow header
        $badMethod = $this->app->handle(new Request(
            'DELETE',
            '/api/v1/medicines/1',
            [],
            $this->authHeaders($device['key'], $token),
            ''
        ));
        self::assertSame(405, $badMethod->statusCode);
        self::assertSame('METHOD_NOT_ALLOWED', json_decode($badMethod->body, true)['error']['code']);
        self::assertSame('GET, PATCH', $badMethod->headers['Allow']);

        // 404 Not Found
        $notFound = $this->request('GET', '/api/v1/unknown', null, $this->authHeaders($device['key'], $token));
        self::assertSame(404, $notFound['status']);
        self::assertSame('NOT_FOUND', $notFound['body']['error']['code']);
    }

    public function testCalibrationIdempotencyReplayAndConflict(): void
    {
        $device = $this->createDevice();
        $user = $this->createUser();
        $token = $this->loginAndGetToken($device['key'], $user['username'], $user['password']);
        $headers = $this->authHeaders($device['key'], $token);

        $med = $this->request('POST', '/api/v1/medicines', ['code' => 'CAL-IDEM', 'name' => 'Metformin'], $headers)['body']['data'];
        $payload = [
            'request_id' => '55555555-5555-4555-8555-555555555555',
            'tare_raw' => -402000,
            'one_piece_raw' => -403200,
            'ten_pieces_raw' => -414000,
            'sample_quantity' => 10,
        ];

        $first = $this->request('POST', "/api/v1/medicines/{$med['id']}/calibrations", $payload, $headers);
        self::assertSame(201, $first['status']);

        $replay = $this->request('POST', "/api/v1/medicines/{$med['id']}/calibrations", $payload, $headers);
        self::assertSame(200, $replay['status']);
        self::assertSame($first['body']['data'], $replay['body']['data']);

        $conflict = $this->request(
            'POST',
            "/api/v1/medicines/{$med['id']}/calibrations",
            array_merge($payload, ['ten_pieces_raw' => -415000]),
            $headers
        );
        self::assertSame(409, $conflict['status']);
        self::assertSame('IDEMPOTENCY_CONFLICT', $conflict['body']['error']['code']);
    }
}
