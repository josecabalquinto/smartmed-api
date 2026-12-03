<?php

declare(strict_types=1);

namespace MedCount\Domain;

use MedCount\Clock;
use MedCount\Database\ConnectionInterface;
use MedCount\Database\UniqueConstraintException;
use MedCount\Http\ApiException;
use MedCount\Validation\Validator;

final class MedicineService
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public function list(array $query): array
    {
        $validator = new Validator();

        $q = trim($query['q'] ?? '');
        if (mb_strlen($q) > 100) {
            $validator->addError('q', 'The q filter must not exceed 100 characters.');
        }

        $archivedParam = strtolower(trim($query['archived'] ?? 'false'));
        $activeFilterSql = match ($archivedParam) {
            '', 'false', '0' => 'm.is_active = 1',
            'true', '1', 'only' => 'm.is_active = 0',
            'all' => '1 = 1',
            default => null,
        };
        if ($activeFilterSql === null) {
            $validator->addError('archived', 'The archived filter must be true, false, or all.');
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

        $where = [$activeFilterSql];
        $params = [];

        if ($q !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($q));
            $pattern = '%' . $escaped . '%';
            $where[] = "(LOWER(m.code) LIKE ? ESCAPE '\\' OR LOWER(m.name) LIKE ? ESCAPE '\\')";
            $params[] = $pattern;
            $params[] = $pattern;
        }

        $whereClause = implode(' AND ', $where);

        $countRow = $this->db->query(
            "SELECT COUNT(*) AS total FROM medicines m WHERE {$whereClause}",
            $params
        )->first();
        $total = (int) ($countRow['total'] ?? 0);
        $totalPages = $total === 0 ? 0 : (int) ceil($total / $perPage);
        $offset = ($page - 1) * $perPage;

        $rows = $this->db->query(
            "SELECT m.id, m.code, m.name, m.strength, m.form, m.low_stock_threshold, m.is_active,
                    m.created_at, m.updated_at,
                    ib.quantity, ib.version AS inventory_version, ib.updated_at AS inventory_updated_at
             FROM medicines m
             INNER JOIN inventory_balances ib ON ib.medicine_id = m.id
             WHERE {$whereClause}
             ORDER BY LOWER(m.name) ASC, m.id ASC
             LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, $offset])
        )->rows;

        return [
            'data' => array_map(fn (array $row): array => self::formatMedicineRow($row), $rows),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function create(array $body): array
    {
        $validator = new Validator();
        $validator->rejectUnknownFields($body, ['code', 'name', 'strength', 'form', 'low_stock_threshold']);

        $code = $validator->requireString($body, 'code', 1, 64);
        $name = $validator->requireString($body, 'name', 1, 200);
        $strength = $validator->optionalNullableString($body, 'strength', 100);
        $form = $validator->optionalNullableString($body, 'form', 100);
        $lowStockThreshold = $validator->optionalInt($body, 'low_stock_threshold', 0, 0, 1000000);
        $validator->throwIfInvalid();

        $nowIso = $this->clock->nowIso();

        try {
            $medicineId = $this->db->transaction(function (ConnectionInterface $tx) use (
                $code,
                $name,
                $strength,
                $form,
                $lowStockThreshold,
                $nowIso
            ): int {
                $insert = $tx->execute(
                    'INSERT INTO medicines (code, name, strength, form, low_stock_threshold, is_active, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, 1, ?, ?)',
                    [$code, $name, $strength, $form, $lowStockThreshold, $nowIso, $nowIso]
                );

                $id = $insert->lastInsertId;
                if ($id === null || $id <= 0) {
                    $row = $tx->query('SELECT id FROM medicines WHERE code = ?', [$code])->first();
                    $id = (int) ($row['id'] ?? 0);
                }

                $tx->execute(
                    'INSERT INTO inventory_balances (medicine_id, quantity, version, updated_at)
                     VALUES (?, NULL, 0, NULL)',
                    [$id]
                );

                return $id;
            });
        } catch (UniqueConstraintException) {
            throw new ApiException(409, 'DUPLICATE_MEDICINE_CODE', 'A medicine with this code already exists.');
        }

        return $this->fetchMedicineById($medicineId);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $medicineId, int $deviceId): array
    {
        $medicine = $this->fetchMedicineById($medicineId);

        $latestCal = $this->db->query(
            'SELECT id, medicine_id, device_id, tare_raw, one_piece_raw, ten_pieces_raw,
                    sample_quantity, units_per_piece, created_at
             FROM calibrations
             WHERE medicine_id = ? AND device_id = ?
             ORDER BY created_at DESC, id DESC
             LIMIT 1',
            [$medicineId, $deviceId]
        )->first();

        $medicine['latest_calibration'] = $latestCal !== null ? CalibrationService::formatCalibrationRow($latestCal) : null;

        return $medicine;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function update(int $medicineId, array $body): array
    {
        $validator = new Validator();
        $validator->rejectUnknownFields($body, ['code', 'name', 'strength', 'form', 'low_stock_threshold', 'is_active']);

        if ($body === []) {
            $validator->addError('body', 'At least one updatable field must be provided.');
            $validator->throwIfInvalid();
        }

        $updates = [];
        $params = [];

        if (array_key_exists('code', $body)) {
            $updates[] = 'code = ?';
            $params[] = $validator->requireString($body, 'code', 1, 64);
        }
        if (array_key_exists('name', $body)) {
            $updates[] = 'name = ?';
            $params[] = $validator->requireString($body, 'name', 1, 200);
        }
        if (array_key_exists('strength', $body)) {
            $updates[] = 'strength = ?';
            $params[] = $validator->optionalNullableString($body, 'strength', 100);
        }
        if (array_key_exists('form', $body)) {
            $updates[] = 'form = ?';
            $params[] = $validator->optionalNullableString($body, 'form', 100);
        }
        if (array_key_exists('low_stock_threshold', $body)) {
            $updates[] = 'low_stock_threshold = ?';
            $params[] = $validator->requireInt($body, 'low_stock_threshold', 0, 1000000);
        }
        if (array_key_exists('is_active', $body)) {
            $updates[] = 'is_active = ?';
            $params[] = $validator->requireBool($body, 'is_active') ? 1 : 0;
        }

        $validator->throwIfInvalid();

        // Ensure medicine exists before updating.
        $this->fetchMedicineById($medicineId);

        $updates[] = 'updated_at = ?';
        $params[] = $this->clock->nowIso();
        $params[] = $medicineId;

        $setClause = implode(', ', $updates);

        try {
            $this->db->execute("UPDATE medicines SET {$setClause} WHERE id = ?", $params);
        } catch (UniqueConstraintException) {
            throw new ApiException(409, 'DUPLICATE_MEDICINE_CODE', 'A medicine with this code already exists.');
        }

        return $this->fetchMedicineById($medicineId);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchMedicineById(int $medicineId): array
    {
        $row = $this->db->query(
            'SELECT m.id, m.code, m.name, m.strength, m.form, m.low_stock_threshold, m.is_active,
                    m.created_at, m.updated_at,
                    ib.quantity, ib.version AS inventory_version, ib.updated_at AS inventory_updated_at
             FROM medicines m
             INNER JOIN inventory_balances ib ON ib.medicine_id = m.id
             WHERE m.id = ?',
            [$medicineId]
        )->first();

        if ($row === null) {
            throw new ApiException(404, 'MEDICINE_NOT_FOUND', 'Medicine not found.');
        }

        return self::formatMedicineRow($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatMedicineRow(array $row): array
    {
        $quantity = $row['quantity'] === null ? null : (int) $row['quantity'];
        $threshold = (int) $row['low_stock_threshold'];

        return [
            'id' => (int) $row['id'],
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'strength' => $row['strength'] === null ? null : (string) $row['strength'],
            'form' => $row['form'] === null ? null : (string) $row['form'],
            'low_stock_threshold' => $threshold,
            'is_active' => (int) $row['is_active'] === 1,
            'quantity' => $quantity,
            'inventory_version' => (int) $row['inventory_version'],
            'low_stock' => $quantity === null ? null : ($quantity <= $threshold),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
