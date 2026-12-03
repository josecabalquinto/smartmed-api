<?php

declare(strict_types=1);

namespace MedCount\Http;

use RuntimeException;

final class ApiException extends RuntimeException
{
    /**
     * @param array<string, list<string>>|null $fields
     * @param array<string, mixed>|null $details
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly string $errorCode,
        string $message,
        public readonly ?array $fields = null,
        public readonly ?array $details = null,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}
