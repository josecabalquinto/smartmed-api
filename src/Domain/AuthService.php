<?php

declare(strict_types=1);

namespace MedCount\Domain;

use MedCount\Clock;
use MedCount\Database\ConnectionInterface;
use MedCount\Http\ApiException;
use MedCount\Security\AuthContext;
use MedCount\Security\Crypto;
use MedCount\Security\RateLimiter;
use MedCount\Validation\Validator;

final class AuthService
{
    // Precomputed bcrypt hash used for constant-time dummy verification when user is not found.
    private const DUMMY_PASSWORD_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Crypto $crypto,
        private readonly RateLimiter $rateLimiter,
        private readonly Clock $clock,
        private readonly int $sessionTtlSeconds,
    ) {
    }

    public function authenticateDevice(?string $rawDeviceKey): AuthContext
    {
        if ($rawDeviceKey === null) {
            throw new ApiException(401, 'DEVICE_UNAUTHORIZED', 'Missing device credential.');
        }

        $trimmed = trim($rawDeviceKey);
        if ($trimmed === '' || strlen($trimmed) > 256) {
            throw new ApiException(401, 'DEVICE_UNAUTHORIZED', 'Invalid or disabled device credential.');
        }

        $keyHash = $this->crypto->hashSecret($trimmed);
        $device = $this->db->query(
            'SELECT id, name, is_active, last_seen_at FROM devices WHERE key_hash = ?',
            [$keyHash]
        )->first();

        if ($device === null || (int) $device['is_active'] !== 1) {
            throw new ApiException(401, 'DEVICE_UNAUTHORIZED', 'Invalid or disabled device credential.');
        }

        $now = $this->clock->now();
        $nowIso = Clock::formatIso($now);
        $lastSeen = $device['last_seen_at'];
        $shouldTouch = $lastSeen === null
            || (Clock::parseIso((string) $lastSeen)->getTimestamp() + 60) <= $now->getTimestamp();

        if ($shouldTouch) {
            $this->db->execute(
                'UPDATE devices SET last_seen_at = ?, updated_at = ? WHERE id = ?',
                [$nowIso, $nowIso, (int) $device['id']]
            );
        }

        return new AuthContext(
            deviceId: (int) $device['id'],
            deviceName: (string) $device['name'],
        );
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function login(AuthContext $deviceCtx, array $body): array
    {
        $validator = new Validator();
        $validator->rejectUnknownFields($body, ['username', 'password']);
        $username = $validator->requireString($body, 'username', 1, 100);
        $password = $validator->requireString($body, 'password', 1, 255, false);
        $validator->throwIfInvalid();

        $this->rateLimiter->assertAllowed($deviceCtx->deviceId, $username);

        $user = $this->db->query(
            'SELECT id, name, username, password_hash, is_active FROM users WHERE username = ?',
            [$username]
        )->first();

        $hashToVerify = $user !== null ? (string) $user['password_hash'] : self::DUMMY_PASSWORD_HASH;
        $passwordMatches = password_verify($password, $hashToVerify);

        if ($user === null || (int) $user['is_active'] !== 1 || !$passwordMatches) {
            $this->rateLimiter->recordFailure($deviceCtx->deviceId, $username);
            throw new ApiException(401, 'INVALID_CREDENTIALS', 'Invalid username or password.');
        }

        $this->rateLimiter->clearUserBucket($deviceCtx->deviceId, $username);

        $token = Crypto::generateOpaqueToken();
        $tokenHash = $this->crypto->hashSecret($token);
        $now = $this->clock->now();
        $nowIso = Clock::formatIso($now);
        $expiresAtIso = Clock::formatIso($now->modify("+{$this->sessionTtlSeconds} seconds"));

        $this->db->execute(
            'INSERT INTO user_sessions (user_id, device_id, token_hash, expires_at, revoked_at, created_at)
             VALUES (?, ?, ?, ?, NULL, ?)',
            [(int) $user['id'], $deviceCtx->deviceId, $tokenHash, $expiresAtIso, $nowIso]
        );

        return [
            'token' => $token,
            'expires_at' => $expiresAtIso,
            'user' => [
                'id' => (int) $user['id'],
                'name' => (string) $user['name'],
                'username' => (string) $user['username'],
            ],
        ];
    }

    public function authenticateSession(AuthContext $deviceCtx, ?string $authorizationHeader): AuthContext
    {
        if ($authorizationHeader === null || !preg_match('/^\s*Bearer\s+([^\s]+)\s*$/i', $authorizationHeader, $matches)) {
            throw new ApiException(401, 'SESSION_UNAUTHORIZED', 'Missing or invalid session authorization header.');
        }

        $token = $matches[1];
        if ($token === '' || strlen($token) > 256) {
            throw new ApiException(401, 'SESSION_UNAUTHORIZED', 'Invalid session token.');
        }

        $tokenHash = $this->crypto->hashSecret($token);
        $row = $this->db->query(
            'SELECT s.id AS session_id, s.user_id, s.device_id, s.expires_at, s.revoked_at,
                    u.name AS user_name, u.username, u.is_active AS user_is_active
             FROM user_sessions s
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = ?',
            [$tokenHash]
        )->first();

        if ($row === null) {
            throw new ApiException(401, 'SESSION_UNAUTHORIZED', 'Invalid or revoked session.');
        }

        if ((int) $row['device_id'] !== $deviceCtx->deviceId) {
            throw new ApiException(401, 'SESSION_UNAUTHORIZED', 'Session is not valid for this device.');
        }

        if ($row['revoked_at'] !== null) {
            throw new ApiException(401, 'SESSION_UNAUTHORIZED', 'Session has been revoked.');
        }

        if ((int) $row['user_is_active'] !== 1) {
            throw new ApiException(401, 'SESSION_UNAUTHORIZED', 'User account is disabled.');
        }

        $expiresAt = (string) $row['expires_at'];
        if ($expiresAt <= $this->clock->nowIso()) {
            throw new ApiException(401, 'SESSION_EXPIRED', 'Session has expired. Please log in again.');
        }

        return $deviceCtx->withSession(
            userId: (int) $row['user_id'],
            userName: (string) $row['user_name'],
            username: (string) $row['username'],
            sessionId: (int) $row['session_id'],
            sessionExpiresAt: $expiresAt,
        );
    }

    public function logout(AuthContext $auth): void
    {
        if ($auth->sessionId === null) {
            return;
        }

        $nowIso = $this->clock->nowIso();
        $this->db->execute(
            'UPDATE user_sessions SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL',
            [$nowIso, $auth->sessionId]
        );
    }
}
