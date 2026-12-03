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

final class InventoryService
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, data: array<string, mixed>}
     */
    public function saveCount(AuthContext $auth, array $body): array
    {
        $validator = new Validator();
        $validator->rejectUnknownFields($body, [
            'request_id',
            'medicine_id',
            'calibration_id',
            'tare_raw',
            'reading_raw',
            'expected_inventory_version',
        ]);

        $requestId = $validator->requireUuid($body, 'request_id');
        $medicineId = $validator->requireInt($body, 'medicine_id', 1);
        $calibrationId = $validator->requireInt($body, 'calibration_id', 1);
        $tareRaw = Hx711Validator::validateReading($validator, $body, 'tare_raw');
        $readingRaw = Hx711Validator::validateReading($validator, $body, 'reading_raw');
        $expectedVersion = $validator->requireInt($body, 'expected_inventory_version', 0);
        $validator->throwIfInvalid();

        $payloadHash = Crypto::hashNormalizedPayload([
            'request_id' => $requestId,
            'medicine_id' => $medicineId,
            'calibration_id' => $calibrationId,
            'tare_raw' => $tareRaw,
            'reading_raw' => $readingRaw,
            'expected_inventory_version' => $expectedVersion,
        ]);

        // Idempotency check MUST precede version conflict and active status checks.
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
            throw new ApiException(409, 'MEDICINE_ARCHIVED', 'Cannot save inventory counts for an archived medicine.');
        }

        $calibration = $this->db->query(
            'SELECT id, medicine_id, device_id, units_per_piece FROM calibrations WHERE id = ?',
            [$calibrationId]
        )->first();
        if ($calibration === null) {
            throw new ApiException(404, 'CALIBRATION_NOT_FOUND', 'Calibration not found.');
        }
        if ((int) $calibration['medicine_id'] !== $medicineId || (int) $calibration['device_id'] !== $auth->deviceId) {
            throw new ApiException(
                422,
                'CALIBRATION_MISMATCH',
                'The specified calibration does not belong to this medicine and authenticated device.'
            );
        }

        // Always use the fresh count tare_raw, never the historical calibration tare_raw.
        $quantity = Hx711Validator::computeCountQuantity(
            $tareRaw,
            $readingRaw,
            (float) $calibration['units_per_piece']
        );

        try {
            $txResult = $this->db->transaction(function (ConnectionInterface $tx) use (
                $auth,
                $requestId,
                $payloadHash,
                $medicineId,
                $calibrationId,
                $tareRaw,
                $readingRaw,
                $expectedVersion,
                $quantity
            ): array {
                $existing = $tx->query(
                    'SELECT id, medicine_id, created_by, request_payload_hash,
                            previous_quantity, quantity, difference, resulting_inventory_version, created_at
                     FROM inventory_counts
                     WHERE device_id = ? AND request_id = ?',
                    [$auth->deviceId, $requestId]
                )->first();

                if ($existing !== null) {
                    $this->assertReplayAuthorized($auth, $existing, $payloadHash);
                    return ['status' => 200, 'data' => self::formatCountResult($existing)];
                }

                $balance = $tx->query(
                    'SELECT quantity, version FROM inventory_balances WHERE medicine_id = ?',
                    [$medicineId]
                )->first();

                if ($balance === null) {
                    throw new ApiException(404, 'MEDICINE_NOT_FOUND', 'Inventory balance record not found.');
                }

                $currentVersion = (int) $balance['version'];
                $previousQuantity = $balance['quantity'] === null ? null : (int) $balance['quantity'];

                if ($currentVersion !== $expectedVersion) {
                    throw new ApiException(
                        409,
                        'INVENTORY_VERSION_CONFLICT',
                        'Inventory balance was updated by another request. Refresh the latest inventory version and retry.',
                        details: [
                            'current_quantity' => $previousQuantity,
                            'current_version' => $currentVersion,
                        ]
                    );
                }

                $difference = $previousQuantity === null ? null : ($quantity - $previousQuantity);
                $newVersion = $currentVersion + 1;
                $nowIso = $this->clock->nowIso();

                $insert = $tx->execute(
                    'INSERT INTO inventory_counts
                     (medicine_id, device_id, calibration_id, created_by, request_id, request_payload_hash,
                      tare_raw, reading_raw, previous_quantity, quantity, difference, resulting_inventory_version, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $medicineId,
                        $auth->deviceId,
                        $calibrationId,
                        $auth->userId,
                        $requestId,
                        $payloadHash,
                        $tareRaw,
                        $readingRaw,
                        $previousQuantity,
                        $quantity,
                        $difference,
                        $newVersion,
                        $nowIso,
                    ]
                );

                $update = $tx->execute(
                    'UPDATE inventory_balances
                     SET quantity = ?, version = ?, updated_at = ?
                     WHERE medicine_id = ? AND version = ?',
                    [$quantity, $newVersion, $nowIso, $medicineId, $expectedVersion]
                );

                if ($update->affectedRows !== 1) {
                    $latest = $tx->query(
                        'SELECT quantity, version FROM inventory_balances WHERE medicine_id = ?',
                        [$medicineId]
                    )->first();
                    throw new ApiException(
                        409,
                        'INVENTORY_VERSION_CONFLICT',
                        'Inventory balance was updated by another request. Refresh the latest inventory version and retry.',
                        details: [
                            'current_quantity' => ($latest !== null && $latest['quantity'] !== null) ? (int) $latest['quantity'] : null,
                            'current_version' => $latest !== null ? (int) $latest['version'] : $currentVersion,
                        ]
                    );
                }

                $countId = $insert->lastInsertId;
                if ($countId === null || $countId <= 0) {
                    $inserted = $tx->query(
                        'SELECT id FROM inventory_counts WHERE device_id = ? AND request_id = ?',
                        [$auth->deviceId, $requestId]
                    )->first();
                    $countId = (int) ($inserted['id'] ?? 0);
                }

                return [
                    'status' => 201,
                    'data' => [
                        'count_id' => $countId,
                        'medicine_id' => $medicineId,
                        'previous_quantity' => $previousQuantity,
                        'quantity' => $quantity,
                        'difference' => $difference,
                        'inventory_version' => $newVersion,
                        'saved_at' => $nowIso,
                    ],
                ];
            });

            return $txResult;
        } catch (UniqueConstraintException) {
            $replay = $this->findIdempotentReplay($auth, $requestId, $payloadHash);
            if ($replay !== null) {
                return ['status' => 200, 'data' => $replay];
            }
            throw new ApiException(409, 'IDEMPOTENCY_CONFLICT', 'Conflicting request_id reuse.');
        }
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public function listCounts(array $query): array
    {
        $validator = new Validator();

        $medicineId = null;
        if (isset($query['medicine_id']) && $query['medicine_id'] !== '') {
            if (filter_var($query['medicine_id'], FILTER_VALIDATE_INT) === false || (int) $query['medicine_id'] < 1) {
                $validator->addError('medicine_id', 'The medicine_id parameter must be a positive integer.');
            } else {
                $medicineId = (int) $query['medicine_id'];
            }
        }

        $page = 1;
        if (isset($query['page']) && $query['page'] !== '') {
            if (filter_var($query['page'], FILTER_VALIDATE_INT) === false || (int) $query['page'] < 1) {
                $validator->addError('page', 'The page parameter must be a positive integer.');
            } else {
                $page = (int) $query['page'];
            }
        }

        $perPage = 20;
        if (isset($query['per_page']) && $query['per_page'] !== '') {
            if (filter_var($query['per_page'], FILTER_VALIDATE_INT) === false || (int) $query['per_page'] < 1) {
                $validator->addError('per_page', 'The per_page parameter must be a positive integer.');
            } else {
                $perPage = min(100, (int) $query['per_page']);
            }
        }

        $validator->throwIfInvalid();

        $whereClause = '1 = 1';
        $params = [];
        if ($medicineId !== null) {
            $whereClause = 'ic.medicine_id = ?';
            $params[] = $medicineId;
        }

        $countRow = $this->db->query(
            "SELECT COUNT(*) AS total FROM inventory_counts ic WHERE {$whereClause}",
            $params
        )->first();
        $total = (int) ($countRow['total'] ?? 0);
        $totalPages = $total === 0 ? 0 : (int) ceil($total / $perPage);
        $offset = ($page - 1) * $perPage;

        $rows = $this->db->query(
            "SELECT ic.id AS count_id, ic.medicine_id, ic.calibration_id,
                    ic.previous_quantity, ic.quantity, ic.difference,
                    ic.resulting_inventory_version, ic.created_at AS saved_at,
                    m.code AS medicine_code, m.name AS medicine_name,
                    u.name AS user_name, d.name AS device_name
             FROM inventory_counts ic
             INNER JOIN medicines m ON m.id = ic.medicine_id
             INNER JOIN users u ON u.id = ic.created_by
             INNER JOIN devices d ON d.id = ic.device_id
             WHERE {$whereClause}
             ORDER BY ic.created_at DESC, ic.id DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, $offset])
        )->rows;

        $items = array_map(static function (array $row): array {
            return [
                'count_id' => (int) $row['count_id'],
                'medicine' => [
                    'id' => (int) $row['medicine_id'],
                    'code' => (string) $row['medicine_code'],
                    'name' => (string) $row['medicine_name'],
                ],
                'user_name' => (string) $row['user_name'],
                'device_name' => (string) $row['device_name'],
                'calibration_id' => (int) $row['calibration_id'],
                'previous_quantity' => $row['previous_quantity'] === null ? null : (int) $row['previous_quantity'],
                'quantity' => (int) $row['quantity'],
                'difference' => $row['difference'] === null ? null : (int) $row['difference'],
                'inventory_version' => (int) $row['resulting_inventory_version'],
                'saved_at' => (string) $row['saved_at'],
            ];
        }, $rows);

        return [
            'data' => $items,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findIdempotentReplay(AuthContext $auth, string $requestId, string $payloadHash): ?array
    {
        $existing = $this->db->query(
            'SELECT id, medicine_id, created_by, request_payload_hash,
                    previous_quantity, quantity, difference, resulting_inventory_version, created_at
             FROM inventory_counts
             WHERE device_id = ? AND request_id = ?',
            [$auth->deviceId, $requestId]
        )->first();

        if ($existing === null) {
            return null;
        }

        $this->assertReplayAuthorized($auth, $existing, $payloadHash);

        return self::formatCountResult($existing);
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

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function formatCountResult(array $row): array
    {
        return [
            'count_id' => (int) $row['id'],
            'medicine_id' => (int) $row['medicine_id'],
            'previous_quantity' => $row['previous_quantity'] === null ? null : (int) $row['previous_quantity'],
            'quantity' => (int) $row['quantity'],
            'difference' => $row['difference'] === null ? null : (int) $row['difference'],
            'inventory_version' => (int) $row['resulting_inventory_version'],
            'saved_at' => (string) $row['created_at'],
        ];
    }
}
