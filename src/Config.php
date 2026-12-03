<?php

declare(strict_types=1);

namespace MedCount;

final class Config
{
    public function __construct(
        public readonly string $appEnv,
        public readonly bool $debug,
        public readonly string $tursoDatabaseUrl,
        public readonly string $tursoAuthToken,
        public readonly int $tursoTimeoutSeconds,
        public readonly string $authPepper,
        public readonly int $sessionTtlSeconds,
        public readonly int $loginRateLimitMaxAttempts,
        public readonly int $loginRateLimitDeviceMaxAttempts,
        public readonly int $loginRateLimitWindowSeconds,
        public readonly int $maxRequestBodyBytes,
    ) {
    }

    public static function fromEnv(): self
    {
        $env = strtolower(trim((string) Env::get('APP_ENV', 'production')));

        return new self(
            appEnv: $env,
            debug: Env::getBool('APP_DEBUG', false),
            tursoDatabaseUrl: trim((string) Env::get('TURSO_DATABASE_URL', '')),
            tursoAuthToken: trim((string) Env::get('TURSO_AUTH_TOKEN', '')),
            tursoTimeoutSeconds: max(1, Env::getInt('TURSO_TIMEOUT_SECONDS', 5)),
            authPepper: (string) Env::get('AUTH_PEPPER', ''),
            sessionTtlSeconds: max(60, Env::getInt('SESSION_TTL_SECONDS', 43200)),
            loginRateLimitMaxAttempts: max(1, Env::getInt('LOGIN_RATE_LIMIT_MAX_ATTEMPTS', 5)),
            loginRateLimitDeviceMaxAttempts: max(1, Env::getInt('LOGIN_RATE_LIMIT_DEVICE_MAX_ATTEMPTS', 20)),
            loginRateLimitWindowSeconds: max(10, Env::getInt('LOGIN_RATE_LIMIT_WINDOW_SECONDS', 900)),
            maxRequestBodyBytes: max(1024, Env::getInt('MAX_REQUEST_BODY_BYTES', 65536)),
        );
    }

    public function isProduction(): bool
    {
        return $this->appEnv === 'production';
    }
}
