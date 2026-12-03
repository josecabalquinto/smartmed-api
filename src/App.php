<?php

declare(strict_types=1);

namespace MedCount;

use MedCount\Database\ConnectionInterface;
use MedCount\Database\DatabaseUnavailableException;
use MedCount\Domain\AuthService;
use MedCount\Domain\CalibrationService;
use MedCount\Domain\InventoryService;
use MedCount\Domain\MedicineService;
use MedCount\Http\ApiException;
use MedCount\Http\Request;
use MedCount\Http\Response;
use MedCount\Security\Crypto;
use MedCount\Security\RateLimiter;
use MedCount\Validation\Validator;
use Throwable;

final class App
{
    private AuthService $authService;
    private MedicineService $medicineService;
    private CalibrationService $calibrationService;
    private InventoryService $inventoryService;

    public function __construct(
        private readonly Config $config,
        ConnectionInterface $db,
        Clock $clock = new Clock(),
    ) {
        $crypto = new Crypto($config->authPepper);
        $rateLimiter = new RateLimiter(
            db: $db,
            clock: $clock,
            maxPerDeviceUser: $config->loginRateLimitMaxAttempts,
            maxPerDevice: $config->loginRateLimitDeviceMaxAttempts,
            windowSeconds: $config->loginRateLimitWindowSeconds,
        );

        $this->authService = new AuthService($db, $crypto, $rateLimiter, $clock, $config->sessionTtlSeconds);
        $this->medicineService = new MedicineService($db, $clock);
        $this->calibrationService = new CalibrationService($db, $clock);
        $this->inventoryService = new InventoryService($db, $clock);
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->dispatch($request);
        } catch (ApiException $e) {
            return Response::fromApiException($e);
        } catch (DatabaseUnavailableException) {
            return Response::fromApiException(new ApiException(
                503,
                'DATABASE_UNAVAILABLE',
                'Database service is temporarily unavailable. Please retry.'
            ));
        } catch (Throwable $e) {
            $message = $this->config->debug && !$this->config->isProduction()
                ? $e->getMessage()
                : 'An unexpected internal error occurred.';

            return Response::fromApiException(new ApiException(
                500,
                'INTERNAL_ERROR',
                $message
            ));
        }
    }

    private function dispatch(Request $request): Response
    {
        $path = rtrim($request->path, '/');
        if ($path === '') {
            $path = '/';
        }
        $method = $request->method;

        // Route table matching /api/v1/*
        if ($path === '/api/v1/auth/login') {
            $this->assertMethod($method, ['POST']);
            $deviceCtx = $this->authService->authenticateDevice($request->header('x-device-key'));
            $data = $this->authService->login($deviceCtx, $request->jsonBody());
            return Response::json(200, ['data' => $data]);
        }

        if ($path === '/api/v1/auth/me') {
            $this->assertMethod($method, ['GET']);
            $auth = $this->authenticateFull($request);
            return Response::json(200, [
                'data' => [
                    'expires_at' => $auth->sessionExpiresAt,
                    'user' => [
                        'id' => $auth->userId,
                        'name' => $auth->userName,
                        'username' => $auth->username,
                    ],
                    'device' => [
                        'id' => $auth->deviceId,
                        'name' => $auth->deviceName,
                    ],
                ],
            ]);
        }

        if ($path === '/api/v1/auth/logout') {
            $this->assertMethod($method, ['POST']);
            $auth = $this->authenticateFull($request);
            $this->authService->logout($auth);
            return Response::noContent();
        }

        if ($path === '/api/v1/medicines') {
            $this->assertMethod($method, ['GET', 'POST']);
            $this->authenticateFull($request);

            if ($method === 'GET') {
                return Response::json(200, $this->medicineService->list($request->query));
            }

            $created = $this->medicineService->create($request->jsonBody());
            return Response::json(201, ['data' => $created]);
        }

        if (preg_match('#^/api/v1/medicines/([^/]+)$#', $path, $m)) {
            $this->assertMethod($method, ['GET', 'PATCH']);
            $auth = $this->authenticateFull($request);
            $medicineId = Validator::parsePositiveRouteId($m[1]);

            if ($method === 'GET') {
                return Response::json(200, ['data' => $this->medicineService->get($medicineId, $auth->deviceId)]);
            }

            return Response::json(200, ['data' => $this->medicineService->update($medicineId, $request->jsonBody())]);
        }

        if (preg_match('#^/api/v1/medicines/([^/]+)/calibrations/latest$#', $path, $m)) {
            $this->assertMethod($method, ['GET']);
            $auth = $this->authenticateFull($request);
            $medicineId = Validator::parsePositiveRouteId($m[1]);

            return Response::json(200, ['data' => $this->calibrationService->getLatest($medicineId, $auth->deviceId)]);
        }

        if (preg_match('#^/api/v1/medicines/([^/]+)/calibrations$#', $path, $m)) {
            $this->assertMethod($method, ['POST']);
            $auth = $this->authenticateFull($request);
            $medicineId = Validator::parsePositiveRouteId($m[1]);

            $result = $this->calibrationService->create($auth, $medicineId, $request->jsonBody());
            return Response::json($result['status'], ['data' => $result['data']]);
        }

        if ($path === '/api/v1/inventory/counts') {
            $this->assertMethod($method, ['GET', 'POST']);
            $auth = $this->authenticateFull($request);

            if ($method === 'GET') {
                return Response::json(200, $this->inventoryService->listCounts($request->query));
            }

            $result = $this->inventoryService->saveCount($auth, $request->jsonBody());
            return Response::json($result['status'], ['data' => $result['data']]);
        }

        throw new ApiException(404, 'NOT_FOUND', 'Endpoint not found.');
    }

    private function authenticateFull(Request $request): \MedCount\Security\AuthContext
    {
        $deviceCtx = $this->authService->authenticateDevice($request->header('x-device-key'));
        return $this->authService->authenticateSession($deviceCtx, $request->header('authorization'));
    }

    /**
     * @param list<string> $allowed
     */
    private function assertMethod(string $method, array $allowed): void
    {
        if (!in_array($method, $allowed, true)) {
            throw new ApiException(
                405,
                'METHOD_NOT_ALLOWED',
                'HTTP method not allowed for this endpoint.',
                headers: ['Allow' => implode(', ', $allowed)]
            );
        }
    }
}
