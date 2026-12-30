<?php
declare(strict_types=1);

namespace Denavand\Http;

use Denavand\LaserCalc\AuditLogger;
use Denavand\LaserCalc\DeviceAuthService;
use Denavand\LaserCalc\SettingsRepository;
use Denavand\LaserCalc\SyncEngineService;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Admin REST Controller for DENAVAND × LaserCalc (`/api/v1/admin/integrations/lasercalc/*`).
 *
 * Every method requires server-side RBAC verification (`$requireAdminPermission`)
 * preserving DENAVAND's existing roles (`owner`, `customer_support`, `order_manager`)
 * and mandatory SMS 2FA enforcement middleware. Mutations require CSRF/Origin checks.
 */
final class LaserCalcAdminController
{
    public function __construct(
        private SettingsRepository $settings,
        private DeviceAuthService $devices,
        private SyncEngineService $sync,
        private AuditLogger $audit,
        private string $apiBaseUrl = ''
    ) {
    }

    /** GET /api/v1/admin/integrations/lasercalc/overview */
    public function overview(callable $requireAdminPermission): void
    {
        $requireAdminPermission('lasercalc.view');
        try {
            $data = $this->sync->getDashboardOverview();
            $data['apiEndpoint'] = rtrim($this->apiBaseUrl, '/') . '/api/v1/lasercalc';
            $this->sendJson(200, ['ok' => true] + $data);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در دریافت وضعیت اتصال LaserCalc.']);
        }
    }

    /** GET /api/v1/admin/integrations/lasercalc/settings */
    public function getSettings(callable $requireAdminPermission): void
    {
        $requireAdminPermission('lasercalc.view');
        try {
            $this->sendJson(200, [
                'ok' => true,
                'settings' => $this->settings->getSettings(),
                'apiEndpoint' => rtrim($this->apiBaseUrl, '/') . '/api/v1/lasercalc',
            ]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در دریافت تنظیمات اتصال.']);
        }
    }

    /** PUT /api/v1/admin/integrations/lasercalc/settings */
    public function updateSettings(callable $requireAdminPermission, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminPermission('lasercalc.manage');
        try {
            $body = $this->readJsonBody();
            $saved = $this->settings->updateSettings($body, (int) $actor['userId'], $actor['ip'] ?? null);
            $this->sendJson(200, ['ok' => true, 'settings' => $saved, 'message' => 'تنظیمات روی سرور ذخیره شد.']);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطای داخلی سرور هنگام ذخیره تنظیمات.']);
        }
    }

    /** GET /api/v1/admin/integrations/lasercalc/devices */
    public function listDevices(callable $requireAdminPermission): void
    {
        $requireAdminPermission('lasercalc.view');
        try {
            $this->sendJson(200, [
                'ok' => true,
                'devices' => $this->devices->listDevices(),
                'activePairingCodes' => $this->devices->listActivePairingCodes(),
            ]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در دریافت فهرست دستگاه‌ها.']);
        }
    }

    /** POST /api/v1/admin/integrations/lasercalc/pairing-codes */
    public function createPairingCode(callable $requireAdminPermission, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminPermission('lasercalc.devices.manage');
        try {
            $body = $this->readJsonBody();
            $code = $this->devices->createPairingCode(
                (string) ($body['intendedDeviceName'] ?? ''),
                (int) $actor['userId'],
                $actor['ip'] ?? null
            );
            $this->sendJson(201, ['ok' => true, 'pairing' => $code]);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در ایجاد کد جفت‌سازی موقت.']);
        }
    }

    /** POST /api/v1/admin/integrations/lasercalc/devices/{id}/status */
    public function setDeviceStatus(int $deviceId, callable $requireAdminPermission, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminPermission('lasercalc.devices.manage');
        try {
            $body = $this->readJsonBody();
            $this->devices->setDeviceStatus(
                $deviceId,
                (string) ($body['status'] ?? ''),
                (int) $actor['userId'],
                $actor['ip'] ?? null,
                isset($body['reason']) ? (string) $body['reason'] : null
            );
            $this->sendJson(200, ['ok' => true, 'message' => 'وضعیت دستگاه به‌روزرسانی شد.']);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در تغییر وضعیت دستگاه.']);
        }
    }

    /** GET /api/v1/admin/integrations/lasercalc/sync/jobs */
    public function listSyncJobs(callable $requireAdminPermission): void
    {
        $requireAdminPermission('lasercalc.view');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 30;
        $this->sendJson(200, ['ok' => true] + $this->sync->listSyncJobs($limit));
    }

    /** POST /api/v1/admin/integrations/lasercalc/sync/trigger */
    public function triggerSync(callable $requireAdminPermission, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminPermission('lasercalc.sync.manage');
        try {
            $body = $this->readJsonBody();
            $job = $this->sync->enqueueSyncJob(
                (string) ($body['resourceType'] ?? 'full'),
                (string) ($body['direction'] ?? 'bidirectional'),
                'manual_admin',
                (int) $actor['userId'],
                isset($body['deviceId']) && is_numeric($body['deviceId']) ? (int) $body['deviceId'] : null,
                isset($body['idempotencyKey']) ? (string) $body['idempotencyKey'] : null
            );
            $this->sendJson(201, ['ok' => true, 'job' => $job]);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در ثبت وظیفه همگام‌سازی.']);
        }
    }

    /** POST /api/v1/admin/integrations/lasercalc/sync/jobs/{id}/retry */
    public function retrySyncJob(int $jobId, callable $requireAdminPermission, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminPermission('lasercalc.sync.manage');
        try {
            $job = $this->sync->retryFailedJob($jobId, (int) $actor['userId'], $actor['ip'] ?? null);
            $this->sendJson(200, ['ok' => true, 'job' => $job]);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در تلاش مجدد وظیفه.']);
        }
    }

    /** POST /api/v1/admin/integrations/lasercalc/sync/pause */
    public function setSyncPaused(bool $paused, callable $requireAdminPermission, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminPermission('lasercalc.sync.manage');
        try {
            $saved = $this->settings->updateSettings(['syncPaused' => $paused], (int) $actor['userId'], $actor['ip'] ?? null);
            $this->sendJson(200, [
                'ok' => true,
                'settings' => $saved,
                'message' => $paused ? 'همگام‌سازی متوقف شد.' : 'همگام‌سازی از سر گرفته شد.',
            ]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در تغییر وضعیت همگام‌سازی.']);
        }
    }

    /** GET /api/v1/admin/integrations/lasercalc/conflicts */
    public function listConflicts(callable $requireAdminPermission): void
    {
        $requireAdminPermission('lasercalc.view');
        $status = isset($_GET['status']) ? (string) $_GET['status'] : 'open';
        $this->sendJson(200, ['ok' => true, 'conflicts' => $this->sync->listConflicts($status)]);
    }

    /** POST /api/v1/admin/integrations/lasercalc/conflicts/{id}/resolve */
    public function resolveConflict(int $conflictId, callable $requireAdminPermission, callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();
        $actor = $requireAdminPermission('lasercalc.conflicts.resolve');
        try {
            $body = $this->readJsonBody();
            $this->sync->resolveConflict(
                $conflictId,
                (string) ($body['resolution'] ?? ''),
                (int) $actor['userId'],
                $actor['ip'] ?? null,
                isset($body['note']) ? (string) $body['note'] : null
            );
            $this->sendJson(200, ['ok' => true, 'message' => 'تعارض با موفقیت تعیین تکلیف شد.']);
        } catch (RuntimeException $e) {
            $this->sendJson($e->getCode() === 403 ? 403 : 400, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            $this->sendJson(422, ['ok' => false, 'message' => $e->getMessage()]);
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در حل تعارض.']);
        }
    }

    /** GET /api/v1/admin/integrations/lasercalc/logs */
    public function listLogs(callable $requireAdminPermission): void
    {
        $requireAdminPermission('lasercalc.view');
        $res = $this->audit->queryAuditLogs([
            'page' => $_GET['page'] ?? 1,
            'perPage' => $_GET['perPage'] ?? 25,
            'eventType' => $_GET['eventType'] ?? null,
            'result' => $_GET['result'] ?? null,
            'severity' => $_GET['severity'] ?? null,
            'deviceId' => $_GET['deviceId'] ?? null,
            'q' => $_GET['q'] ?? null,
        ]);
        $this->sendJson(200, ['ok' => true] + $res);
    }

    /** GET /api/v1/admin/integrations/lasercalc/financials */
    public function listInventoryAdjustments(callable $requireAdminPermission): void
    {
        try{$requireAdminPermission('lasercalc.view');$status=(string)($_GET['status']??'pending_review');$limit=max(1,min(100,(int)($_GET['limit']??50)));$this->sendJson(200,['ok'=>true,'items'=>$this->sync->listInventoryAdjustments($status,$limit)]);}
        catch(Throwable $e){$this->sendException($e);}
    }

    public function reviewInventoryAdjustment(int $id,callable $requireAdminPermission,callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();$actor=$requireAdminPermission('lasercalc.inventory.review');
        try{$body=$this->readJsonBody();$result=$this->sync->reviewInventoryAdjustment($id,(string)($body['decision']??''),(int)$actor['userId'],$actor['ip']??null,(string)($body['note']??''));$this->sendJson(200,['ok'=>true,'adjustment'=>$result]);}
        catch(Throwable $e){$this->sendException($e);}
    }

    public function listCostProposals(callable $requireAdminPermission): void
    {
        try{$requireAdminPermission('lasercalc.view');$status=(string)($_GET['status']??'pending');$limit=max(1,min(100,(int)($_GET['limit']??50)));$this->sendJson(200,['ok'=>true,'items'=>$this->sync->listCostProposals($status,$limit)]);}
        catch(Throwable $e){$this->sendException($e);}
    }

    public function reviewCostProposal(int $id,callable $requireAdminPermission,callable $verifyCsrfOrigin): void
    {
        $verifyCsrfOrigin();$actor=$requireAdminPermission('lasercalc.costs.review');
        try{$body=$this->readJsonBody();$this->sync->reviewCostProposal($id,(string)($body['decision']??''),(int)$actor['userId'],$actor['ip']??null,(string)($body['note']??''));$this->sendJson(200,['ok'=>true]);}
        catch(Throwable $e){$this->sendException($e);}
    }

    public function financialSummary(callable $requireAdminPermission, ?callable $denavandSalesProvider = null): void
    {
        $requireAdminPermission('lasercalc.financial.view');
        try {
            $this->sendJson(200, ['ok' => true] + $this->sync->getFinancialSummary($denavandSalesProvider));
        } catch (Throwable) {
            $this->sendJson(500, ['ok' => false, 'message' => 'خطا در دریافت گزارش مالی یکپارچه.']);
        }
    }

    private function sendException(Throwable $e): void
    {
        $code=(int)$e->getCode();if($e instanceof InvalidArgumentException)$code=422;
        if(!in_array($code,[400,401,403,404,409,422],true))$code=500;
        $this->sendJson($code,['ok'=>false,'message'=>$code>=500?'خطای داخلی در پردازش درخواست LaserCalc.':$e->getMessage()]);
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
