#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$opts = cliParseOptions($argv);
$idRaw = $opts['id'] ?? null;
$nameRaw = $opts['name'] ?? null;

if ($idRaw === null && $nameRaw === null) {
    cliFail('Provide --id=<device_id> or --name=<device_name>.');
}

try {
    $db = cliDatabase();
    $now = cliClock()->nowIso();

    if ($idRaw !== null) {
        if (!preg_match('/^[1-9][0-9]*$/', (string) $idRaw)) {
            cliFail('Invalid device id.');
        }
        $device = $db->query('SELECT id, name, is_active FROM devices WHERE id = ?', [(int) $idRaw])->first();
    } else {
        $matches = $db->query('SELECT id, name, is_active FROM devices WHERE name = ?', [trim((string) $nameRaw)])->rows;
        if (count($matches) > 1) {
            cliFail('Multiple devices share that name. Specify --id=<device_id> instead.');
        }
        $device = $matches[0] ?? null;
    }

    if ($device === null) {
        cliFail('Device not found.');
    }

    if ((int) $device['is_active'] === 0) {
        fwrite(STDOUT, "Device '{$device['name']}' (id: {$device['id']}) is already disabled.\n");
        exit(0);
    }

    $db->execute(
        'UPDATE devices SET is_active = 0, updated_at = ? WHERE id = ?',
        [$now, (int) $device['id']]
    );

    fwrite(STDOUT, "Disabled device '{$device['name']}' (id: {$device['id']}).\n");
} catch (Throwable $e) {
    cliFail($e->getMessage());
}
