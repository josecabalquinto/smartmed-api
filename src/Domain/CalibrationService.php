<?php

declare(strict_types=1);

namespace MedCount\Domain;

use MedCount\Clock;
use MedCount\Database\ConnectionInterface;
use MedCount\Database\UniqueConstraintException;
use MedCount\Http\ApiException;
use MedCount\Security\AuthContext;
use MedCount\Security\Crypto;
use MedCount\Validation\Validator;

final class CalibrationService
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getLatest(int $medicineId, int $deviceId): array
    {
        $med = $this->db->query('SELECT id FROM medicines WHERE id = ?', [$medicineId])->first();
        if ($med === null) {
            throw new ApiException(404, 'MEDICINE_NOT_FOUND', 'Medicine not found.');
        }

        $row = $this->db->query(
            'SELECT id, medicine_id, device_id, tare_raw, one_piece_raw, ten_pieces_raw,
                    sample_quantity, units_per_piece, created_at
             FROM calibrations
             WHERE medicine_id = ? AND device_id = ?
             ORDER BY created_at DESC, id DESC
             LIMIT 1',
            [$medicineId, $deviceId]
        )->first();

        if ($row === null) {
            throw new ApiException(404, 'CALIBRATION_NOT_FOUND', 'No calibration found for this medicine and device.');
        }

        return self::formatCalibrationRow($row);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, data: array<string, mixed>}
     */
    public function create(AuthContext $auth, int $medicineId, array $body): array
    {
        $validator = new Validator();
        $validator->rejectUnknownFields($body, ['request_id', 'tare_raw', 'one_piece_raw', 'ten_pieces_raw', 'sample_quantity']);

        $requestId = $validator->requireUuid($body, 'request_id');
        $tareRaw = Hx711Validator::validateReading($validator, $body, 'tare_raw');
        $onePieceRaw = Hx711Validator::validateReading($validator, $body, 'one_piece_raw');
        $tenPiecesRaw = Hx711Validator::validateReading($validator, $body, 'ten_pieces_raw');
        $sampleQuantity = $validator->requireInt($body, 'sample_quantity', 10, 10);
        $validator->throwIfInvalid();

        $payloadHash = Crypto::hashNormalizedPayload([
            'medicine_id' => $medicineId,
            'request_id' => $requestId,
            'tare_raw' => $tareRaw,
            'one_piece_raw' => $onePieceRaw,
            'ten_pieces_raw' => $tenPiecesRaw,
            'sample_quantity' => $sampleQuantity,
        ]);

        $replay = $this->findIdempotentReplay($auth, $requestId, $payloadHash);
        if ($replay !== null) {
            return ['status' => 200, 'data' => $replay];
        }

        $medicine = $this->db->query(
            'SELECT id, is_active FROM medicines WHERE id = ?',
            [$medicineId]
        )->first();
        if ($medicine === null) {
            throw new ApiException(404, 'MEDICINE_NOT_FOUND', 'Medicine not found.');
        }
        if ((int) $medicine['is_active'] !== 1) {
            throw new ApiException(409, 'MEDICINE_ARCHIVED', 'Cannot calibrate an archived medicine.');
        }

        $unitsPerPiece = Hx711Validator::computeUnitsPerPiece($tareRaw, $onePieceRaw, $tenPiecesRaw);
        $nowIso = $this->clock->nowIso();

        try {
            $createdRow = $this->db->transaction(function (ConnectionInterface $tx) use (
                $auth,
                $medicineId,
                $requestId,
                $payloadHash,
                $tareRaw,
                $onePieceRaw,
                $tenPiecesRaw,
                $sampleQuantity,
                $unitsPerPiece,
                $nowIso
            ): ?array {
                $existing = $tx->query(
                    'SELECT id, medicine_id, device_id, created_by, request_payload_hash,
                            tare_raw, one_piece_raw, ten_pieces_raw, sample_quantity, units_per_piece, created_at
                     FROM calibrations
                     WHERE device_id = ? AND request_id = ?',
                    [$auth->deviceId, $requestId]
                )->first();

                if ($existing !== null) {
                    $this->assertReplayAuthorized($auth, $existing, $payloadHash);
                    return null;
                }

                $insert = $tx->execute(
                    'INSERT INTO calibrations
                     (medicine_id, device_id, created_by, request_id, request_payload_hash,
                      tare_raw, one_piece_raw, ten_pieces_raw, sample_quantity, units_per_piece, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $medicineId,
                        $auth->deviceId,
                        $auth->userId,
                        $requestId,
                        $payloadHash,
                        $tareRaw,
                        $onePieceRaw,
                        $tenPiecesRaw,
                        $sampleQuantity,
                        $unitsPerPiece,
                        $nowIso,
                    ]
                );

                $row = $tx->query(
                    'SELECT id, medicine_id, device_id, tare_raw, one_piece_raw, ten_pieces_raw,
                            sample_quantity, units_per_piece, created_at
                     FROM calibrations
                     WHERE id = ?',
                    [$insert->lastInsertId]
                )->first();

                if ($row !== null) {
                    return $row;
                }

                return [
                    'id' => $insert->lastInsertId,
                    'medicine_id' => $medicineId,
                    'device_id' => $auth->deviceId,
                    'tare_raw' => $tareRaw,
                    'one_piece_raw' => $onePieceRaw,
                    'ten_pieces_raw' => $tenPiecesRaw,
                    'sample_quantity' => $sampleQuantity,
                    'units_per_piece' => $unitsPerPiece,
                    'created_at' => $nowIso,
                ];
            });
        } catch (UniqueConstraintException) {
            $replay = $this->findIdempotentReplay($auth, $requestId, $payloadHash);
            if ($replay !== null) {
                return ['status' => 200, 'data' => $replay];
            }
            throw new ApiException(409, 'IDEMPOTENCY_CONFLICT', 'Conflicting request_id reuse.');
        }

        if ($createdRow === null) {
            $replay = $this->findIdempotentReplay($auth, $requestId, $payloadHash);
            if ($replay !== null) {
                return ['status' => 200, 'data' => $replay];
            }
            throw new ApiException(409, 'IDEMPOTENCY_CONFLICT', 'Conflicting request_id reuse.');
        }

        return [
            'status' => 201,
            'data' => self::formatCalibrationRow($createdRow),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatCalibrationRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'medicine_id' => (int) $row['medicine_id'],
            'device_id' => (int) $row['device_id'],
            'tare_raw' => (int) $row['tare_raw'],
            'one_piece_raw' => (int) $row['one_piece_raw'],
            'ten_pieces_raw' => (int) $row['ten_pieces_raw'],
            'sample_quantity' => (int) $row['sample_quantity'],
            'units_per_piece' => (float) $row['units_per_piece'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findIdempotentReplay(AuthContext $auth, string $requestId, string $payloadHash): ?array
    {
        $existing = $this->db->query(
            'SELECT id, medicine_id, device_id, created_by, request_payload_hash,
                    tare_raw, one_piece_raw, ten_pieces_raw, sample_quantity, units_per_piece, created_at
             FROM calibrations
             WHERE device_id = ? AND request_id = ?',
            [$auth->deviceId, $requestId]
        )->first();

        if ($existing === null) {
            return null;
        }

        $this->assertReplayAuthorized($auth, $existing, $payloadHash);

        return self::formatCalibrationRow($existing);
    }

    /**
     * @param array<string, mixed> $existing
     */
    private function assertReplayAuthorized(AuthContext $auth, array $existing, string $payloadHash): void
    {
        if ((int) $existing['created_by'] !== $auth->userId) {
            throw new ApiException(403, 'FORBIDDEN', 'This request_id belongs to another user.');
        }

        if (!hash_equals((string) $existing['request_payload_hash'], $payloadHash)) {
            throw new ApiException(409, 'IDEMPOTENCY_CONFLICT', 'The request_id was already used with a different payload.');
        }
    }
}
