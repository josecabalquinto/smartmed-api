<?php

declare(strict_types=1);

use MedCount\App;
use MedCount\Clock;
use MedCount\Config;
use MedCount\Database\TursoHttpConnection;
use MedCount\Env;
use MedCount\Http\ApiException;
use MedCount\Http\Request;
use MedCount\Http\Response;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
Env::loadFile($root . '/.env');

$config = Config::fromEnv();

try {
    if ($config->tursoDatabaseUrl === '') {
        Response::fromApiException(new ApiException(
            503,
            'DATABASE_UNAVAILABLE',
            'Database service is not configured.'
        ))->send();
        exit;
    }

    $request = Request::fromGlobals($config->maxRequestBodyBytes);
    $db = new TursoHttpConnection(
        $config->tursoDatabaseUrl,
        $config->tursoAuthToken,
        $config->tursoTimeoutSeconds
    );

    $app = new App($config, $db, new Clock());
    $app->handle($request)->send();
} catch (ApiException $e) {
    Response::fromApiException($e)->send();
} catch (Throwable $e) {
    $message = $config->debug && !$config->isProduction()
        ? $e->getMessage()
        : 'An unexpected internal error occurred.';

    Response::fromApiException(new ApiException(500, 'INTERNAL_ERROR', $message))->send();
}
