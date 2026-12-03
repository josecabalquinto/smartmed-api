<?php

declare(strict_types=1);

use MedCount\Clock;
use MedCount\Config;
use MedCount\Database\TursoHttpConnection;
use MedCount\Env;
use MedCount\Security\Crypto;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
Env::loadFile($root . '/.env');

function cliFail(string $message, int $code = 1): never
{
    fwrite(STDERR, "Error: {$message}\n");
    exit($code);
}

function cliDatabase(): TursoHttpConnection
{
    $config = Config::fromEnv();
    if ($config->tursoDatabaseUrl === '') {
        cliFail('TURSO_DATABASE_URL is not configured.');
    }

    return new TursoHttpConnection(
        $config->tursoDatabaseUrl,
        $config->tursoAuthToken,
        $config->tursoTimeoutSeconds
    );
}

function cliCrypto(): Crypto
{
    $config = Config::fromEnv();

    return new Crypto($config->authPepper);
}

function cliClock(): Clock
{
    return new Clock();
}

/**
 * Parse --key=value or --key value CLI options.
 *
 * @param list<string> $argv
 * @return array<string, string>
 */
function cliParseOptions(array $argv): array
{
    $options = [];
    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if (!str_starts_with($arg, '--')) {
            continue;
        }
        $stripped = substr($arg, 2);
        $eqPos = strpos($stripped, '=');
        if ($eqPos !== false) {
            $key = substr($stripped, 0, $eqPos);
            $val = substr($stripped, $eqPos + 1);
            $options[$key] = $val;
        } elseif ($i + 1 < $count && !str_starts_with($argv[$i + 1], '--')) {
            $options[$stripped] = $argv[++$i];
        } else {
            $options[$stripped] = '1';
        }
    }

    return $options;
}

function cliPrompt(string $label, bool $hidden = false): string
{
    fwrite(STDOUT, $label);
    if ($hidden && strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN') {
        system('stty -echo');
        $line = fgets(STDIN);
        system('stty echo');
        fwrite(STDOUT, "\n");
    } else {
        $line = fgets(STDIN);
    }

    return $line === false ? '' : rtrim($line, "\r\n");
}
