<?php

declare(strict_types=1);

namespace MedCount\Security;

final class Crypto
{
    public function __construct(
        private readonly string $pepper = '',
    ) {
    }

    public function hashSecret(string $plaintext): string
    {
        if ($this->pepper !== '') {
            return hash_hmac('sha256', $plaintext, $this->pepper);
        }

        return hash('sha256', $plaintext);
    }

    public static function generateOpaqueToken(string $prefix = ''): string
    {
        return $prefix . bin2hex(random_bytes(32));
    }

    /**
     * Canonical SHA-256 hash of a normalized payload array for idempotency checks.
     *
     * @param array<string, mixed> $payload
     */
    public static function hashNormalizedPayload(array $payload): string
    {
        $sorted = self::sortRecursive($payload);
        $encoded = json_encode($sorted, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return hash('sha256', $encoded);
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function sortRecursive(array $data): array
    {
        if (!array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::sortRecursive($value);
            }
        }

        return $data;
    }
}
