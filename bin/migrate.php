#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

use MedCount\Database\Migrator;

try {
    $db = cliDatabase();
    $migrator = new Migrator($db, dirname(__DIR__) . '/migrations', cliClock());
    $applied = $migrator->migrate();

    if ($applied === []) {
        fwrite(STDOUT, "No pending migrations.\n");
    } else {
        foreach ($applied as $version) {
            fwrite(STDOUT, "Applied migration: {$version}\n");
        }
    }
} catch (Throwable $e) {
    cliFail($e->getMessage());
}
