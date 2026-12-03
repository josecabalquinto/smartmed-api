<?php

declare(strict_types=1);

namespace MedCount\Validation;

use MedCount\Http\ApiException;

final class Validator
{
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /** @var array<string, list<string>> */
    private array $errors = [];

    /**
     * Reject any key not present in $allowedFields.
     *
     * @param array<string, mixed> $input
     * @param list<string> $allowedFields
     */
    public function rejectUnknownFields(array $input, array $allowedFields): void
    {
        $allowed = array_flip($allowedFields);
        foreach (array_keys($input) as $key) {
            if (!isset($allowed[$key])) {
                $this->addError((string) $key, "The {$key} field is not supported.");
            }
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    public function requireString(
        array $input,
        string $field,
        int $minLength = 1,
        int $maxLength = 255,
        bool $trim = true,
    ): string {
        if (!array_key_exists($field, $input) || $input[$field] === null) {
            $this->addError($field, "The {$field} field is required.");
            return '';
        }

        if (!is_string($input[$field])) {
            $this->addError($field, "The {$field} field must be a string.");
            return '';
        }

        $value = $trim ? trim($input[$field]) : $input[$field];
        $len = mb_strlen($value);
        if ($len < $minLength) {
            $this->addError(
                $field,
                $minLength === 1
                    ? "The {$field} field is required."
                    : "The {$field} field must be at least {$minLength} characters."
            );
            return $value;
        }

        if ($len > $maxLength) {
            $this->addError($field, "The {$field} field must not exceed {$maxLength} characters.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function optionalNullableString(
        array $input,
        string $field,
        int $maxLength = 255,
    ): ?string {
        if (!array_key_exists($field, $input) || $input[$field] === null) {
            return null;
        }

        if (!is_string($input[$field])) {
            $this->addError($field, "The {$field} field must be a string or null.");
            return null;
        }

        $value = trim($input[$field]);
        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > $maxLength) {
            $this->addError($field, "The {$field} field must not exceed {$maxLength} characters.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function requireUuid(array $input, string $field): string
    {
        $value = $this->requireString($input, $field, 36, 36);
        if ($value !== '' && preg_match(self::UUID_PATTERN, $value) !== 1) {
            $this->addError($field, "The {$field} field must be a valid UUID.");
        }

        return strtolower($value);
    }

    /**
     * @param array<string, mixed> $input
     */
    public function requireInt(
        array $input,
        string $field,
        ?int $min = null,
        ?int $max = null,
    ): int {
        if (!array_key_exists($field, $input) || $input[$field] === null) {
            $this->addError($field, "The {$field} field is required.");
            return 0;
        }

        if (!is_int($input[$field])) {
            $this->addError($field, "The {$field} field must be an integer.");
            return 0;
        }

        $value = $input[$field];
        if ($min !== null && $value < $min) {
            $this->addError($field, "The {$field} field must be at least {$min}.");
        }
        if ($max !== null && $value > $max) {
            $this->addError($field, "The {$field} field must not exceed {$max}.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function optionalInt(
        array $input,
        string $field,
        int $default,
        ?int $min = null,
        ?int $max = null,
    ): int {
        if (!array_key_exists($field, $input)) {
            return $default;
        }

        return $this->requireInt($input, $field, $min, $max);
    }

    /**
     * @param array<string, mixed> $input
     */
    public function requireBool(array $input, string $field): bool
    {
        if (!array_key_exists($field, $input) || $input[$field] === null) {
            $this->addError($field, "The {$field} field is required.");
            return false;
        }

        if (!is_bool($input[$field])) {
            $this->addError($field, "The {$field} field must be a boolean.");
            return false;
        }

        return $input[$field];
    }

    public function addError(string $field, string $message): void
    {
        $this->errors[$field] ??= [];
        $this->errors[$field][] = $message;
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    public function throwIfInvalid(string $message = 'Please check the submitted fields.'): void
    {
        if ($this->errors !== []) {
            throw new ApiException(422, 'VALIDATION_ERROR', $message, $this->errors);
        }
    }

    public static function parsePositiveRouteId(string $raw): int
    {
        if (!preg_match('/^[1-9][0-9]*$/', $raw)) {
            throw new ApiException(404, 'NOT_FOUND', 'Resource not found.');
        }

        $id = (int) $raw;
        if ($id <= 0) {
            throw new ApiException(404, 'NOT_FOUND', 'Resource not found.');
        }

        return $id;
    }
}
