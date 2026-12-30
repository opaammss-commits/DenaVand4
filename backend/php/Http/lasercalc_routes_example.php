<?php
declare(strict_types=1);

/**
 * DENAVAND × LaserCalc — Reference Router Wiring (Shared Hosting PHP 8.2+)
 *
 * Place this logic inside your existing PHP front controller (outside public_html
 * where possible). No Composer, no Node.js, no Docker required.
 *
 * Required server env vars:
 *   - DENAVAND_LASERCALC_TOKEN_PEPPER (base64 32+ random bytes)
 *   - DENAVAND_LASERCALC_STORAGE_DIR  (absolute path OUTSIDE public_html)
 *
 * Required existing DENAVAND callables injected by your host app:
 *   - $pdo                      : PDO connection to existing DENAVAND MySQL/MariaDB DB
 *   - $requireAdminPermission   : fn(string $permission): array{userId: int, ip: ?string}
 *                                 MUST verify existing session, mandatory SMS 2FA, and RBAC
 *                                 (`owner`, `customer_support`, `order_manager`).
 *   - $verifyCsrfOrigin         : fn(): void (verifies CSRF token & Same-Origin on cookie mutations)
 */

require_once __DIR__ . '/../LaserCalc/autoload.php';

use Denavand\Http\LaserCalcAdminController;
use Denavand\Http\LaserCalcApiController;
use Denavand\LaserCalc\AuditLogger;
use Denavand\LaserCalc\DeviceAuthService;
use Denavand\LaserCalc\FileVaultService;
use Denavand\LaserCalc\RateLimiter;
use Denavand\LaserCalc\SecurityHelper;
use Denavand\LaserCalc\SettingsRepository;
use Denavand\LaserCalc\SyncEngineService;

function dispatchLaserCalcRoute(
    string $method,
    string $path,
    PDO $pdo,
    string $appBaseUrl,
    callable $requireAdminPermission,
    callable $verifyCsrfOrigin,
    callable $productProvider,
    callable $orderProvider,
    callable $customerProvider,
    ?callable $applyOrderProductionStatus = null,
    ?callable $denavandSalesProvider = null
): bool {
    $security = new SecurityHelper();
    $rateLimiter = new RateLimiter($pdo);
    $audit = new AuditLogger($pdo);
    $settings = new SettingsRepository($pdo, $audit);
    $deviceAuth = new DeviceAuthService($pdo, $security, $settings, $audit, $rateLimiter);
    $syncEngine = new SyncEngineService($pdo, $settings, $deviceAuth, $audit);
    $fileVault = new FileVaultService($pdo, $settings, $audit);

    $admin = new LaserCalcAdminController($settings, $deviceAuth, $syncEngine, $audit, $appBaseUrl);
    $api = new LaserCalcApiController($deviceAuth, $settings, $syncEngine, $fileVault);

    // ---- Admin Routes (/api/v1/admin/integrations/lasercalc/*) ----
    if ($method === 'GET' && $path === '/api/v1/admin/integrations/lasercalc/overview') {
        $admin->overview($requireAdminPermission);
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/admin/integrations/lasercalc/settings') {
        $admin->getSettings($requireAdminPermission);
        return true;
    }
    if ($method === 'PUT' && $path === '/api/v1/admin/integrations/lasercalc/settings') {
        $admin->updateSettings($requireAdminPermission, $verifyCsrfOrigin);
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/admin/integrations/lasercalc/devices') {
        $admin->listDevices($requireAdminPermission);
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/admin/integrations/lasercalc/pairing-codes') {
        $admin->createPairingCode($requireAdminPermission, $verifyCsrfOrigin);
        return true;
    }
    if ($method === 'POST' && preg_match('#^/api/v1/admin/integrations/lasercalc/devices/(\d+)/status$#', $path, $m)) {
        $admin->setDeviceStatus((int) $m[1], $requireAdminPermission, $verifyCsrfOrigin);
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/admin/integrations/lasercalc/sync/jobs') {
        $admin->listSyncJobs($requireAdminPermission);
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/admin/integrations/lasercalc/sync/trigger') {
        $admin->triggerSync($requireAdminPermission, $verifyCsrfOrigin);
        return true;
    }
    if ($method === 'POST' && preg_match('#^/api/v1/admin/integrations/lasercalc/sync/jobs/(\d+)/retry$#', $path, $m)) {
        $admin->retrySyncJob((int) $m[1], $requireAdminPermission, $verifyCsrfOrigin);
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/admin/integrations/lasercalc/sync/pause') {
        $admin->setSyncPaused(true, $requireAdminPermission, $verifyCsrfOrigin);
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/admin/integrations/lasercalc/sync/resume') {
        $admin->setSyncPaused(false, $requireAdminPermission, $verifyCsrfOrigin);
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/admin/integrations/lasercalc/conflicts') {
        $admin->listConflicts($requireAdminPermission);
        return true;
    }
    if ($method === 'POST' && preg_match('#^/api/v1/admin/integrations/lasercalc/conflicts/(\d+)/resolve$#', $path, $m)) {
        $admin->resolveConflict((int) $m[1], $requireAdminPermission, $verifyCsrfOrigin);
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/admin/integrations/lasercalc/logs') {
        $admin->listLogs($requireAdminPermission);
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/admin/integrations/lasercalc/financials') {
        $admin->financialSummary($requireAdminPermission, $denavandSalesProvider);
        return true;
    }

    // ---- LaserCalc Desktop API Routes (/api/v1/lasercalc/*) ----
    if ($method === 'POST' && $path === '/api/v1/lasercalc/auth/pair') {
        $api->pair();
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/lasercalc/auth/refresh') {
        $api->refresh();
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/lasercalc/device/me') {
        $api->deviceInfo();
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/lasercalc/device/disconnect') {
        $api->disconnect();
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/lasercalc/products') {
        $api->listProducts($productProvider);
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/lasercalc/products/cost-proposals') {
        $api->submitCostProposal();
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/lasercalc/orders') {
        $api->listOrders($orderProvider);
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/lasercalc/orders/production-status') {
        $api->updateProductionStatus($applyOrderProductionStatus);
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/lasercalc/customers') {
        $api->listCustomers($customerProvider);
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/lasercalc/inventory/adjustments') {
        $api->submitInventoryAdjustment();
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/lasercalc/financials/workshop-entries') {
        $api->submitWorkshopFinancial();
        return true;
    }
    if ($method === 'GET' && $path === '/api/v1/lasercalc/financials/summary') {
        $api->financialSummary($denavandSalesProvider);
        return true;
    }
    if ($method === 'POST' && $path === '/api/v1/lasercalc/files') {
        $api->uploadFile();
        return true;
    }
    if ($method === 'GET' && preg_match('#^/api/v1/lasercalc/files/(lcfile_[a-f0-9]{24})$#', $path, $m)) {
        $api->downloadFile($m[1]);
        return true;
    }

    return false;
}
