#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

use MedCount\Security\Crypto;

$opts = cliParseOptions($argv);
$name = trim($opts['name'] ?? cliPrompt('Device name (e.g., Counter-ESP32-01): '));

if ($name === '' || mb_strlen($name) > 120) {
    cliFail('Device name must be between 1 and 120 characters.');
}

try {
    $db = cliDatabase();
    $crypto = cliCrypto();
    $now = cliClock()->nowIso();

    $plaintextKey = Crypto::generateOpaqueToken('dk_');
    $keyHash = $crypto->hashSecret($plaintextKey);

    $result = $db->execute(
        'INSERT INTO devices (name, key_hash, is_active, last_seen_at, created_at, updated_at)
         VALUES (?, ?, 1, NULL, ?, ?)',
        [$name, $keyHash, $now, $now]
    );

    $id = $result->lastInsertId ?? '?';
    fwrite(STDOUT, "Provisioned device '{$name}' (id: {$id}).\n");
    fwrite(STDOUT, "X-Device-Key (displayed ONCE, store securely in ESP32 NVS):\n{$plaintextKey}\n");
} catch (Throwable $e) {
    cliFail($e->getMessage());
}
