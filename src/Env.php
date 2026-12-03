<?php

declare(strict_types=1);

namespace MedCount;

final class Env
{
    public static function loadFile(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }

            $name = trim(substr($trimmed, 0, $pos));
            $value = trim(substr($trimmed, $pos + 1));

            if ($name === '') {
                continue;
            }

            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"') && strlen($value) >= 2)
                || (str_starts_with($value, "'") && str_ends_with($value, "'") && strlen($value) >= 2)
            ) {
                $value = substr($value, 1, -1);
            }

            // Do not overwrite already-set platform environment variables.
            if (getenv($name) === false && !array_key_exists($name, $_ENV)) {
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
                putenv("{$name}={$value}");
            }
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($value === false || $value === null) {
            return $default;
        }

        return (string) $value;
    }

    public static function getInt(string $key, int $default): int
    {
        $raw = self::get($key);
        if ($raw === null || trim($raw) === '' || filter_var($raw, FILTER_VALIDATE_INT) === false) {
            return $default;
        }

        return (int) $raw;
    }

    public static function getBool(string $key, bool $default): bool
    {
        $raw = self::get($key);
        if ($raw === null || trim($raw) === '') {
            return $default;
        }

        return match (strtolower(trim($raw))) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => $default,
        };
    }
}
