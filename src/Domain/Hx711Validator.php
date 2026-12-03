<?php

declare(strict_types=1);

namespace MedCount\Domain;

use MedCount\Http\ApiException;
use MedCount\Validation\Validator;

/**
 * Validates signed 24-bit HX711 raw ADC readings and computes calibration / count values.
 */
final class Hx711Validator
{
    public const HX711_MIN_SIGNED_24BIT = -8388608;
    public const HX711_MAX_SIGNED_24BIT = 8388607;
    public const REQUIRED_SAMPLE_QUANTITY = 10;

    /**
     * Validate a raw HX711 integer reading within (-8388608, 8388607), rejecting saturation endpoints.
     */
    public static function validateReading(Validator $validator, array $input, string $field): int
    {
        $value = $validator->requireInt($input, $field, self::HX711_MIN_SIGNED_24BIT, self::HX711_MAX_SIGNED_24BIT);
        if (!$validator->hasErrors() && ($value === self::HX711_MIN_SIGNED_24BIT || $value === self::HX711_MAX_SIGNED_24BIT)) {
            $validator->addError($field, "The {$field} reading is at HX711 saturation endpoint.");
        }

        return $value;
    }

    /**
     * Compute signed units_per_piece from validated calibration samples.
     * Preserves negative load-cell polarity and fractional results.
     */
    public static function computeUnitsPerPiece(int $tareRaw, int $onePieceRaw, int $tenPiecesRaw): float
    {
        $oneNet = $onePieceRaw - $tareRaw;
        $tenNet = $tenPiecesRaw - $tareRaw;

        if ($tenNet === 0 || $oneNet === 0) {
            throw new ApiException(
                422,
                'INVALID_CALIBRATION_SIGNAL',
                'Calibration samples produced zero net signal relative to tare.',
                ['ten_pieces_raw' => ['Calibration factor cannot be zero.']]
            );
        }

        $sameDirection = ($oneNet > 0 && $tenNet > 0) || ($oneNet < 0 && $tenNet < 0);
        if (!$sameDirection) {
            throw new ApiException(
                422,
                'INVALID_CALIBRATION_SIGNAL',
                'One-piece and ten-piece net signals must share the same nonzero direction.',
                ['one_piece_raw' => ['One-piece signal direction does not match ten-piece signal direction.']]
            );
        }

        if (abs($tenNet) <= abs($oneNet)) {
            throw new ApiException(
                422,
                'INVALID_CALIBRATION_SIGNAL',
                'Ten-piece net signal magnitude must exceed one-piece net signal magnitude.',
                ['ten_pieces_raw' => ['Ten-piece signal magnitude must exceed one-piece signal magnitude.']]
            );
        }

        return $tenNet / (float) self::REQUIRED_SAMPLE_QUANTITY;
    }

    /**
     * Compute piece quantity using the fresh count tare and explicit half-up rounding for nonnegative counts.
     */
    public static function computeCountQuantity(int $tareRaw, int $readingRaw, float $unitsPerPiece): int
    {
        if ($unitsPerPiece == 0.0 || !is_finite($unitsPerPiece)) {
            throw new ApiException(422, 'INVALID_CALIBRATION_SIGNAL', 'Calibration factor is invalid.');
        }

        $netReading = $readingRaw - $tareRaw;
        if ($netReading === 0) {
            return 0;
        }

        $unrounded = $netReading / $unitsPerPiece;
        if ($unrounded < 0.0) {
            throw new ApiException(
                422,
                'NEGATIVE_COUNT_READING',
                'Calculated piece count is negative; ensure the scale was tared properly before counting.',
                ['reading_raw' => ['Calculated unrounded count must be non-negative.']]
            );
        }

        return (int) round($unrounded, 0, PHP_ROUND_HALF_UP);
    }
}
