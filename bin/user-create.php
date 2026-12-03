#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

use MedCount\Database\UniqueConstraintException;

$opts = cliParseOptions($argv);

$name = trim($opts['name'] ?? cliPrompt('Full name: '));
$username = trim($opts['username'] ?? cliPrompt('Username: '));
$password = $opts['password'] ?? cliPrompt('Password (min 12 chars): ', true);

if ($name === '' || mb_strlen($name) > 120) {
    cliFail('Name must be between 1 and 120 characters.');
}
if ($username === '' || mb_strlen($username) > 100) {
    cliFail('Username must be between 1 and 100 characters.');
}
if (mb_strlen($password) < 12 || mb_strlen($password) > 255) {
    cliFail('Password must be between 12 and 255 characters.');
}

try {
    $db = cliDatabase();
    $now = cliClock()->nowIso();
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $result = $db->execute(
        'INSERT INTO users (name, username, password_hash, is_active, created_at, updated_at)
         VALUES (?, ?, ?, 1, ?, ?)',
        [$name, $username, $hash, $now, $now]
    );

    $id = $result->lastInsertId ?? '?';
    fwrite(STDOUT, "Created user '{$username}' (id: {$id}).\n");
} catch (UniqueConstraintException) {
    cliFail("Username '{$username}' already exists.");
} catch (Throwable $e) {
    cliFail($e->getMessage());
}
