<?php

declare(strict_types=1);

namespace MedCount\Tests;

final class AuthTest extends TestCase
{
    public function testLoginMeAndLogoutFlow(): void
    {
        $device = $this->createDevice('ESP32-Bench');
        $user = $this->createUser('Alice', 'alice', 'VerySecurePass!99');

        $login = $this->request('POST', '/api/v1/auth/login', [
            'username' => 'alice',
            'password' => 'VerySecurePass!99',
        ], ['X-Device-Key' => $device['key']]);

        self::assertSame(200, $login['status']);
        self::assertSame('no-store', $login['headers']['Cache-Control']);
        $token = $login['body']['data']['token'];
        self::assertNotEmpty($token);
        self::assertSame('2026-12-03T13:00:00Z', $login['body']['data']['expires_at']);
        self::assertSame($user['id'], $login['body']['data']['user']['id']);
        self::assertSame('alice', $login['body']['data']['user']['username']);

        // Plaintext token must never be stored in user_sessions
        $row = $this->db->query('SELECT token_hash FROM user_sessions WHERE user_id = ?', [$user['id']])->first();
        self::assertNotNull($row);
        self::assertNotSame($token, $row['token_hash']);
        self::assertSame($this->crypto->hashSecret($token), $row['token_hash']);

        // GET /auth/me succeeds
        $me = $this->request('GET', '/api/v1/auth/me', null, $this->authHeaders($device['key'], $token));
        self::assertSame(200, $me['status']);
        self::assertSame('alice', $me['body']['data']['user']['username']);
        self::assertSame('ESP32-Bench', $me['body']['data']['device']['name']);

        // POST /auth/logout returns 204 and revokes session
        $logout = $this->request('POST', '/api/v1/auth/logout', null, $this->authHeaders($device['key'], $token));
        self::assertSame(204, $logout['status']);
        self::assertSame('', $logout['raw']);

        // Subsequent request with revoked token fails
        $afterLogout = $this->request('GET', '/api/v1/auth/me', null, $this->authHeaders($device['key'], $token));
        self::assertSame(401, $afterLogout['status']);
        self::assertSame('SESSION_UNAUTHORIZED', $afterLogout['body']['error']['code']);
    }

    public function testSessionExpirationReturnsSessionExpired(): void
    {
        $device = $this->createDevice();
        $this->createUser('Bob', 'bob', 'Password!12345');
        $token = $this->loginAndGetToken($device['key'], 'bob', 'Password!12345');

        $this->advanceSeconds(3601);

        $me = $this->request('GET', '/api/v1/auth/me', null, $this->authHeaders($device['key'], $token));
        self::assertSame(401, $me['status']);
        self::assertSame('SESSION_EXPIRED', $me['body']['error']['code']);
    }

    public function testSessionIsBoundToAuthenticatedDevice(): void
    {
        $deviceA = $this->createDevice('ESP32-A');
        $deviceB = $this->createDevice('ESP32-B');
        $this->createUser('Cara', 'cara', 'Password!12345');

        $token = $this->loginAndGetToken($deviceA['key'], 'cara', 'Password!12345');

        $res = $this->request('GET', '/api/v1/auth/me', null, $this->authHeaders($deviceB['key'], $token));
        self::assertSame(401, $res['status']);
        self::assertSame('SESSION_UNAUTHORIZED', $res['body']['error']['code']);
    }

    public function testDisabledUserCannotLoginOrContinueUsingExistingSession(): void
    {
        $device = $this->createDevice();
        $user = $this->createUser('Dan', 'dan', 'Password!12345', true);
        $token = $this->loginAndGetToken($device['key'], 'dan', 'Password!12345');

        // Disable user
        $this->db->execute('UPDATE users SET is_active = 0 WHERE id = ?', [$user['id']]);

        // Existing session is rejected
        $me = $this->request('GET', '/api/v1/auth/me', null, $this->authHeaders($device['key'], $token));
        self::assertSame(401, $me['status']);
        self::assertSame('SESSION_UNAUTHORIZED', $me['body']['error']['code']);

        // New login fails with generic error
        $login = $this->request('POST', '/api/v1/auth/login', [
            'username' => 'dan',
            'password' => 'Password!12345',
        ], ['X-Device-Key' => $device['key']]);
        self::assertSame(401, $login['status']);
        self::assertSame('INVALID_CREDENTIALS', $login['body']['error']['code']);
        self::assertSame('Invalid username or password.', $login['body']['error']['message']);
    }

    public function testDisabledDeviceCannotAuthenticateOrUseEndpoints(): void
    {
        $device = $this->createDevice('ESP32-Disabled', true);
        $this->createUser('Eve', 'eve', 'Password!12345');
        $token = $this->loginAndGetToken($device['key'], 'eve', 'Password!12345');

        $this->db->execute('UPDATE devices SET is_active = 0 WHERE id = ?', [$device['id']]);

        $me = $this->request('GET', '/api/v1/auth/me', null, $this->authHeaders($device['key'], $token));
        self::assertSame(401, $me['status']);
        self::assertSame('DEVICE_UNAUTHORIZED', $me['body']['error']['code']);

        $login = $this->request('POST', '/api/v1/auth/login', [
            'username' => 'eve',
            'password' => 'Password!12345',
        ], ['X-Device-Key' => $device['key']]);
        self::assertSame(401, $login['status']);
        self::assertSame('DEVICE_UNAUTHORIZED', $login['body']['error']['code']);
    }

    public function testGenericLoginErrorAndDbBackedRateLimiting(): void
    {
        $device = $this->createDevice();
        $this->createUser('Frank', 'frank', 'CorrectPassword!1');

        for ($i = 0; $i < 5; $i++) {
            $fail = $this->request('POST', '/api/v1/auth/login', [
                'username' => 'frank',
                'password' => 'WrongPassword',
            ], ['X-Device-Key' => $device['key']]);
            self::assertSame(401, $fail['status']);
            self::assertSame('INVALID_CREDENTIALS', $fail['body']['error']['code']);
            self::assertSame('Invalid username or password.', $fail['body']['error']['message']);
        }

        // 6th attempt triggers DB-backed 429 RATE_LIMITED with Retry-After even across a fresh App instance
        $freshApp = new \MedCount\App($this->config, $this->db, $this->clock);
        $blocked = $this->request('POST', '/api/v1/auth/login', [
            'username' => 'frank',
            'password' => 'CorrectPassword!1',
        ], ['X-Device-Key' => $device['key']], [], $freshApp);

        self::assertSame(429, $blocked['status']);
        self::assertSame('RATE_LIMITED', $blocked['body']['error']['code']);
        self::assertArrayHasKey('Retry-After', $blocked['headers']);
        self::assertGreaterThan(0, (int) $blocked['headers']['Retry-After']);

        // Window expires
        $this->advanceSeconds(901);
        $allowed = $this->request('POST', '/api/v1/auth/login', [
            'username' => 'frank',
            'password' => 'CorrectPassword!1',
        ], ['X-Device-Key' => $device['key']], [], $freshApp);
        self::assertSame(200, $allowed['status']);
    }
}
