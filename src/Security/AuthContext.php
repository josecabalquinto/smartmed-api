<?php

declare(strict_types=1);

namespace MedCount\Security;

final class AuthContext
{
    public function __construct(
        public readonly int $deviceId,
        public readonly string $deviceName,
        public readonly ?int $userId = null,
        public readonly ?string $userName = null,
        public readonly ?string $username = null,
        public readonly ?int $sessionId = null,
        public readonly ?string $sessionExpiresAt = null,
    ) {
    }

    public function withSession(
        int $userId,
        string $userName,
        string $username,
        int $sessionId,
        string $sessionExpiresAt,
    ): self {
        return new self(
            deviceId: $this->deviceId,
            deviceName: $this->deviceName,
            userId: $userId,
            userName: $userName,
            username: $username,
            sessionId: $sessionId,
            sessionExpiresAt: $sessionExpiresAt,
        );
    }
}
