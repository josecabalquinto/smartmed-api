<?php

declare(strict_types=1);

namespace MedCount\Security;

use MedCount\Clock;
use MedCount\Database\ConnectionInterface;
use MedCount\Http\ApiException;

/**
 * Database-backed rate limiter for stateless/serverless environments.
 */
final class RateLimiter
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Clock $clock,
        private readonly int $maxPerDeviceUser,
        private readonly int $maxPerDevice,
        private readonly int $windowSeconds,
    ) {
    }

    public function assertAllowed(int $deviceId, string $username): void
    {
        $now = $this->clock->now();
        $nowIso = Clock::formatIso($now);
        $nowTs = $now->getTimestamp();

        $buckets = $this->bucketLimits($deviceId, $username);

        foreach ($buckets as $bucketKey => $limit) {
            $row = $this->db->query(
                'SELECT attempts, expires_at FROM login_rate_limits WHERE bucket_key = ?',
                [$bucketKey]
            )->first();

            if ($row === null) {
                continue;
            }

            $expiresAtIso = (string) $row['expires_at'];
            if ($expiresAtIso <= $nowIso) {
                continue;
            }

            if ((int) $row['attempts'] >= $limit) {
                $retryAfter = max(1, Clock::parseIso($expiresAtIso)->getTimestamp() - $nowTs);
                throw new ApiException(
                    statusCode: 429,
                    errorCode: 'RATE_LIMITED',
                    message: 'Too many failed login attempts. Please try again later.',
                    headers: ['Retry-After' => (string) $retryAfter],
                );
            }
        }
    }

    public function recordFailure(int $deviceId, string $username): void
    {
        $now = $this->clock->now();
        $nowIso = Clock::formatIso($now);
        $expiresAtIso = Clock::formatIso($now->modify("+{$this->windowSeconds} seconds"));
        $buckets = array_keys($this->bucketLimits($deviceId, $username));

        $this->db->transaction(function (ConnectionInterface $tx) use ($buckets, $nowIso, $expiresAtIso): void {
            foreach ($buckets as $bucketKey) {
                $row = $tx->query(
                    'SELECT attempts, expires_at FROM login_rate_limits WHERE bucket_key = ?',
                    [$bucketKey]
                )->first();

                if ($row === null || (string) $row['expires_at'] <= $nowIso) {
                    $tx->execute(
                        'INSERT OR REPLACE INTO login_rate_limits (bucket_key, attempts, window_started_at, expires_at, updated_at)
                         VALUES (?, 1, ?, ?, ?)',
                        [$bucketKey, $nowIso, $expiresAtIso, $nowIso]
                    );
                } else {
                    $tx->execute(
                        'UPDATE login_rate_limits SET attempts = attempts + 1, updated_at = ? WHERE bucket_key = ?',
                        [$nowIso, $bucketKey]
                    );
                }
            }
        });
    }

    public function clearUserBucket(int $deviceId, string $username): void
    {
        $nowIso = $this->clock->nowIso();
        $userBucket = $this->userBucketKey($deviceId, $username);

        $this->db->execute(
            'DELETE FROM login_rate_limits WHERE bucket_key = ? OR expires_at <= ?',
            [$userBucket, $nowIso]
        );
    }

    /**
     * @return array<string, int>
     */
    private function bucketLimits(int $deviceId, string $username): array
    {
        return [
            $this->userBucketKey($deviceId, $username) => $this->maxPerDeviceUser,
            $this->deviceBucketKey($deviceId) => $this->maxPerDevice,
        ];
    }

    private function userBucketKey(int $deviceId, string $username): string
    {
        return 'login:device:' . $deviceId . ':user:' . hash('sha256', mb_strtolower(trim($username)));
    }

    private function deviceBucketKey(int $deviceId): string
    {
        return 'login:device:' . $deviceId;
    }
}
