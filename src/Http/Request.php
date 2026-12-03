<?php

declare(strict_types=1);

namespace MedCount\Http;

final class Request
{
    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $query
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        array $headers,
        public readonly string $rawBody,
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }
        $this->headers = $normalized;
    }

    public static function fromGlobals(int $maxBodyBytes): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace('_', '-', strtolower(substr($key, 5)));
                $headers[$name] = $value;
            } elseif ($key === 'CONTENT_TYPE') {
                $headers['content-type'] = $value;
            } elseif ($key === 'CONTENT_LENGTH') {
                $headers['content-length'] = $value;
            }
        }

        if (function_exists('getallheaders')) {
            $all = getallheaders();
            if (is_array($all)) {
                foreach ($all as $name => $value) {
                    if (is_string($name) && is_string($value)) {
                        $headers[strtolower($name)] = $value;
                    }
                }
            }
        }

        $contentLength = isset($headers['content-length']) ? (int) $headers['content-length'] : 0;
        if ($contentLength > $maxBodyBytes) {
            throw new ApiException(413, 'PAYLOAD_TOO_LARGE', 'Request body exceeds maximum allowed size.');
        }

        $rawBody = '';
        $stream = fopen('php://input', 'rb');
        if ($stream !== false) {
            $rawBody = (string) stream_get_contents($stream, $maxBodyBytes + 1);
            fclose($stream);
            if (strlen($rawBody) > $maxBodyBytes) {
                throw new ApiException(413, 'PAYLOAD_TOO_LARGE', 'Request body exceeds maximum allowed size.');
            }
        }

        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $query[$k] = (string) $v;
            }
        }

        return new self($method, $path, $query, $headers, $rawBody);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function queryParam(string $name, ?string $default = null): ?string
    {
        return $this->query[$name] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonBody(): array
    {
        $contentType = $this->header('content-type') ?? '';
        $mediaType = strtolower(trim(explode(';', $contentType)[0]));
        if ($mediaType !== 'application/json') {
            throw new ApiException(415, 'UNSUPPORTED_MEDIA_TYPE', 'Content-Type must be application/json.');
        }

        if (trim($this->rawBody) === '') {
            throw new ApiException(400, 'MALFORMED_JSON', 'Request body must be valid JSON.');
        }

        try {
            $decoded = json_decode($this->rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiException(400, 'MALFORMED_JSON', 'Request body contains malformed JSON.');
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new ApiException(400, 'MALFORMED_JSON', 'Request body must be a JSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
