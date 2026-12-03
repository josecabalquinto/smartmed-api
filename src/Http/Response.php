<?php

declare(strict_types=1);

namespace MedCount\Http;

final class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly string $body,
        public readonly array $headers = [],
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $extraHeaders
     */
    public static function json(int $statusCode, array $payload, array $extraHeaders = []): self
    {
        $headers = array_merge([
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ], $extraHeaders);

        return new self(
            $statusCode,
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            $headers,
        );
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function noContent(array $extraHeaders = []): self
    {
        $headers = array_merge([
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ], $extraHeaders);

        return new self(204, '', $headers);
    }

    public static function fromApiException(ApiException $e): self
    {
        $error = [
            'code' => $e->errorCode,
            'message' => $e->getMessage(),
        ];

        if ($e->fields !== null && $e->fields !== []) {
            $error['fields'] = $e->fields;
        }

        if ($e->details !== null && $e->details !== []) {
            $error['details'] = $e->details;
        }

        return self::json($e->statusCode, ['error' => $error], $e->headers);
    }

    public function send(): void
    {
        http_response_code($this->statusCode);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        if ($this->statusCode !== 204 && $this->body !== '') {
            echo $this->body;
        }
    }
}
