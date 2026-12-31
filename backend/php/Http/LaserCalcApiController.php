<?php
declare(strict_types=1);

namespace Denavand\Http;

use Denavand\LaserCalc\DeviceAuthService;
use Denavand\LaserCalc\FileVaultService;
use Denavand\LaserCalc\SettingsRepository;
use Denavand\LaserCalc\SyncEngineService;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Versioned HTTPS REST API Controller for LaserCalc Desktop (`/api/v1/lasercalc/*`).
 *
 * SECURITY:
 *  - Every endpoint (except `/auth/pair` and `/auth/refresh`) requires a valid Bearer
 *    access token bound to an active, non-revoked desktop device.
 *  - No wildcard CORS headers are emitted.
 *  - Selling price, payment status, refunds, and customer credentials remain DENAVAND-only.
 */
final class LaserCalcApiController
{
    public function __construct(
        private DeviceAuthService $auth,
        private SettingsRepository $settings,
        private SyncEngineService $sync,
        private FileVaultService $files
    ) {
    }

    /** POST /api/v1/lasercalc/auth/pair */
    public function pair(): void
    {
        try {
            $body = $this->readJsonBody();
            $res = $this->auth->pairDevice($body, $this->clientIp(), $this->userAgent());
            $this->sendJson(201, ['ok' => true] + $res);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'code' => 'INVALID_PAIRING_REQUEST', 'message' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            $code = $this->httpCode($e->getCode(), 401);
            $this->sendJson($code, ['ok' => false, 'code' => 'PAIRING_FAILED', 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'code' => 'SERVER_ERROR', 'message' => 'خطای داخلی سرور.']);
        }
    }

    /** POST /api/v1/lasercalc/auth/refresh */
    public function refresh(): void
    {
        try {
            $body = $this->readJsonBody();
            $bundle = $this->auth->refreshToken((string) ($body['refreshToken'] ?? ''), $this->clientIp(), $this->userAgent());
            $this->sendJson(200, ['ok' => true, 'auth' => $bundle]);
        } catch (RuntimeException $e) {
            $this->sendJson($this->httpCode($e->getCode(), 401), ['ok' => false, 'code' => 'REFRESH_FAILED', 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'code' => 'SERVER_ERROR', 'message' => 'خطای داخلی سرور.']);
        }
    }

    /** GET /api/v1/lasercalc/device/me */
    public function deviceInfo(): void
    {
        $this->withDeviceAuth(function (array $device): void {
            $cfg = $this->settings->getSettings();
            $this->sendJson(200, [
                'ok' => true,
                'apiVersion' => $cfg['apiVersion'],
                'serverTime' => gmdate('Y-m-d H:i:s') . 'Z',
                'device' => [
                    'id' => $device['id'],
                    'deviceUid' => $device['deviceUid'],
                    'deviceName' => $device['deviceName'],
                ],
                'syncCapabilities' => [
                    'products' => $cfg['syncProductsEnabled'],
                    'orders' => $cfg['syncOrdersEnabled'],
                    'customers' => $cfg['syncCustomersEnabled'],
                    'inventory' => $cfg['syncInventoryEnabled'],
                    'productionStatus' => $cfg['syncProductionStatusEnabled'],
                    'financial' => $cfg['syncFinancialEnabled'],
                    'files' => $cfg['syncFilesEnabled'],
                    'paused' => $cfg['syncPaused'],
                    'intervalMinutes' => $cfg['syncIntervalMinutes'],
                ],
            ]);
        });
    }

    /** POST /api/v1/lasercalc/device/disconnect */
    public function disconnect(): void
    {
        $this->withDeviceAuth(function (array $device): void {
            $this->auth->disconnectDevice($device['id'], $device['tokenFamily'], $this->clientIp());
            $this->sendJson(200, ['ok' => true, 'message' => 'دستگاه با موفقیت قطع اتصال شد.']);
        });
    }

    /**
     * GET /api/v1/lasercalc/products?cursor=&limit=
     * @param callable(?string, int): array{items: array<int, array<string, mixed>>, nextCursor: ?string} $productProvider
     */
    public function listProducts(callable $productProvider): void
    {
        $this->withDeviceAuth(function (array $device) use ($productProvider): void {
            $cfg = $this->settings->getSettings();
            if (!$cfg['syncProductsEnabled']) {
                $this->sendJson(403, ['ok' => false, 'code' => 'MODULE_DISABLED', 'message' => 'همگام‌سازی محصولات غیرفعال است.']);
                return;
            }
            $cursor = isset($_GET['cursor']) ? (string) $_GET['cursor'] : null;
            $limit = min(100, max(1, (int) ($_GET['limit'] ?? 50)));
            $result = $productProvider($cursor, $limit);
            if (!empty($result['nextCursor'])) {
                $this->sync->advanceCursor($device['id'], 'products', (string) $result['nextCursor'], count($result['items']));
            }
            $this->sendJson(200, ['ok' => true, 'serverTime' => gmdate('Y-m-d H:i:s') . 'Z'] + $result);
        });
    }

    /** POST /api/v1/lasercalc/products/cost-proposals */
    public function submitCostProposal(): void
    {
        $this->withDeviceAuth(function (array $device): void {
            $body = $this->readJsonBody();
            $res = $this->sync->submitProductCostProposal($device['id'], $body, $this->clientIp());
            $this->sendJson($res['duplicate'] ? 200 : 201, ['ok' => true] + $res);
        }, true);
    }

    /**
     * GET /api/v1/lasercalc/orders?cursor=&limit=
     * @param callable(?string, int): array{items: array<int, array<string, mixed>>, nextCursor: ?string} $orderProvider
     */
    public function listOrders(callable $orderProvider): void
    {
        $this->withDeviceAuth(function (array $device) use ($orderProvider): void {
            $cfg = $this->settings->getSettings();
            if (!$cfg['syncOrdersEnabled']) {
                $this->sendJson(403, ['ok' => false, 'code' => 'MODULE_DISABLED', 'message' => 'همگام‌سازی سفارش‌ها غیرفعال است.']);
                return;
            }
            $cursor = isset($_GET['cursor']) ? (string) $_GET['cursor'] : null;
            $limit = min(100, max(1, (int) ($_GET['limit'] ?? 50)));
            $result = $orderProvider($cursor, $limit);
            if (!empty($result['nextCursor'])) {
                $this->sync->advanceCursor($device['id'], 'orders', (string) $result['nextCursor'], count($result['items']));
            }
            $this->sendJson(200, ['ok' => true, 'serverTime' => gmdate('Y-m-d H:i:s') . 'Z'] + $result);
        });
    }

    /**
     * POST /api/v1/lasercalc/orders/production-status
     * @param callable(string, string, ?int, ?string, int, ?string): bool|null $applyOrderProductionStatus
     */
    public function updateProductionStatus(?callable $applyOrderProductionStatus = null): void
    {
        $this->withDeviceAuth(function (array $device) use ($applyOrderProductionStatus): void {
            $body = $this->readJsonBody();
            $res = $this->sync->submitProductionUpdate($device['id'], $body, $this->clientIp(), $applyOrderProductionStatus);
            $this->sendJson($res['duplicate'] ? 200 : 201, ['ok' => true] + $res);
        }, true);
    }

    /**
     * GET /api/v1/lasercalc/customers?cursor=&limit=
     * Applies strict data minimization (ZERO credentials/OTPs/tokens).
     * @param callable(?string, int): array{items: array<int, array<string, mixed>>, nextCursor: ?string} $customerProvider
     */
    public function listCustomers(callable $customerProvider): void
    {
        $this->withDeviceAuth(function (array $device) use ($customerProvider): void {
            $cfg = $this->settings->getSettings();
            if (!$cfg['syncCustomersEnabled']) {
                $this->sendJson(403, ['ok' => false, 'code' => 'MODULE_DISABLED', 'message' => 'همگام‌سازی مشتریان غیرفعال است.']);
                return;
            }
            $cursor = isset($_GET['cursor']) ? (string) $_GET['cursor'] : null;
            $limit = min(100, max(1, (int) ($_GET['limit'] ?? 50)));
            $raw = $customerProvider($cursor, $limit);
            $safeItems = array_map(
                static fn (array $c): array => SyncEngineService::minimizeCustomerForWorkshop($c),
                $raw['items']
            );
            if (!empty($raw['nextCursor'])) {
                $this->sync->advanceCursor($device['id'], 'customers', (string) $raw['nextCursor'], count($safeItems));
            }
            $this->sendJson(200, ['ok' => true, 'items' => $safeItems, 'nextCursor' => $raw['nextCursor'] ?? null]);
        });
    }

    /** POST /api/v1/lasercalc/inventory/adjustments */
    public function submitInventoryAdjustment(): void
    {
        $this->withDeviceAuth(function (array $device): void {
            $body = $this->readJsonBody();
            $res = $this->sync->submitInventoryAdjustment($device['id'], $body, $this->clientIp());
            $this->sendJson($res['duplicate'] ? 200 : 201, ['ok' => true] + $res);
        }, true);
    }

    /** POST /api/v1/lasercalc/financials/workshop-entries */
    public function submitWorkshopFinancial(): void
    {
        $this->withDeviceAuth(function (array $device): void {
            $body = $this->readJsonBody();
            $res = $this->sync->submitWorkshopFinancialEntry($device['id'], $body, $this->clientIp());
            $this->sendJson($res['duplicate'] ? 200 : 201, ['ok' => true] + $res);
        }, true);
    }

    /**
     * GET /api/v1/lasercalc/financials/summary
     * @param callable(): array<string, mixed>|null $denavandSalesProvider
     */
    public function financialSummary(?callable $denavandSalesProvider = null): void
    {
        $this->withDeviceAuth(function (): void {
            $cfg = $this->settings->getSettings();
            if (!$cfg['syncFinancialEnabled']) {
                $this->sendJson(403, ['ok' => false, 'code' => 'MODULE_DISABLED', 'message' => 'گزارش‌های مالی یکپارچه غیرفعال است.']);
                return;
            }
            $this->sendJson(200, ['ok' => true] + $this->sync->getFinancialSummary($denavandSalesProvider));
        });
    }

    /** POST /api/v1/lasercalc/files */
    public function uploadFile(): void
    {
        $this->withDeviceAuth(function (array $device): void {
            if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
                throw new InvalidArgumentException('فایلی با کلید file ارسال نشده است.');
            }
            $entityType = (string) ($_POST['entityType'] ?? 'workshop');
            $entityId = isset($_POST['entityId']) ? (string) $_POST['entityId'] : null;
            $meta = $this->files->storeUpload($_FILES['file'], $entityType, $entityId, $device['id'], null, $this->clientIp());
            $this->sendJson(201, ['ok' => true, 'file' => $meta]);
        }, true);
    }

    /** GET /api/v1/lasercalc/files/{fileUid} */
    public function downloadFile(string $fileUid): void
    {
        $this->withDeviceAuth(function (array $device) use ($fileUid): void {
            $info = $this->files->resolveDownload($fileUid, $device['id'], null, $this->clientIp());
            header('Content-Type: ' . $info['mimeType']);
            header('Content-Length: ' . (string) $info['sizeBytes']);
            header('Content-Disposition: attachment; filename="' . rawurlencode($info['originalName']) . '"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            readfile($info['absolutePath']);
        });
    }

    /** @param callable(array{id: int, deviceUid: string, deviceName: string, tokenId: int, tokenFamily: string}): void $handler */
    private function withDeviceAuth(callable $handler, bool $requireReplayHeaders = false): void
    {
        try {
            $device = $this->auth->authenticateDevice(
                $_SERVER['HTTP_AUTHORIZATION'] ?? null,
                $this->clientIp(),
                $this->userAgent(),
                $_SERVER['HTTP_X_DENAVAND_TIMESTAMP'] ?? null,
                $_SERVER['HTTP_X_DENAVAND_NONCE'] ?? null,
                $requireReplayHeaders
            );
            $handler($device);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'code' => 'VALIDATION_ERROR', 'message' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            $code = $this->httpCode($e->getCode(), 401);
            $this->sendJson($code, ['ok' => false, 'code' => 'AUTH_OR_POLICY_ERROR', 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'code' => 'SERVER_ERROR', 'message' => 'خطای داخلی سرور.']);
        }
    }

    /** @return array<string, mixed> */
    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('بدنه درخواست باید JSON معتبر باشد.');
        }
        return $decoded;
    }

    private function clientIp(): ?string
    {
        return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null;
    }

    private function userAgent(): ?string
    {
        return isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null;
    }

    private function httpCode(int $code, int $fallback): int
    {
        return ($code >= 400 && $code <= 599) ? $code : $fallback;
    }

    /** @param array<string, mixed> $payload */
    private function sendJson(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    }
}
