<?php
declare(strict_types=1);

namespace Denavand\LaserCalc;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Core DENAVAND × LaserCalc synchronization engine, conflict review queue,
 * idempotent inventory ledger, cost proposal staging, production status mapper,
 * and workshop financial reporter.
 *
 * AUTHORITATIVE DATA BOUNDARIES:
 *  - Selling price (`products.price`): DENAVAND only. LaserCalc submits separate proposals.
 *  - Online payment/refund status: DENAVAND only. LaserCalc may never alter payment fields.
 *  - Production progress, material usage, workshop costs/expenses: LaserCalc only.
 */
final class SyncEngineService
{
    public function __construct(
        private PDO $pdo,
        private SettingsRepository $settings,
        private DeviceAuthService $devices,
        private AuditLogger $audit
    ) {
    }

    /**
     * Builds honest real-time dashboard metrics strictly from MySQL records.
     * NEVER synthesizes fake online status or fake sync numbers.
     *
     * @return array<string, mixed>
     */
    public function getDashboardOverview(): array
    {
        $cfg = $this->settings->getSettings();
        $deviceList = $this->devices->listDevices();

        $registeredCount = count($deviceList);
        $activeCount = count(array_filter($deviceList, static fn (array $d): bool => $d['status'] === 'active'));
        $onlineCount = count(array_filter($deviceList, static fn (array $d): bool => $d['isCurrentlyOnline']));

        $stats = $this->pdo->query(
            "SELECT
               SUM(CASE WHEN status IN ('pending', 'running') THEN 1 ELSE 0 END) AS pending_jobs,
               SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_jobs,
               MAX(CASE WHEN status = 'completed' THEN finished_at ELSE NULL END) AS last_success_at,
               MAX(CASE WHEN status = 'failed' THEN finished_at ELSE NULL END) AS last_failure_at
             FROM integration_sync_jobs
             WHERE integration_key = 'lasercalc'"
        );
        $jobRow = $stats !== false ? ($stats->fetch(PDO::FETCH_ASSOC) ?: []) : [];

        $mapCounts = $this->pdo->query(
            "SELECT entity_type, COUNT(*) AS cnt
             FROM integration_id_mappings
             WHERE integration_key = 'lasercalc'
             GROUP BY entity_type"
        );
        $syncedByType = ['order' => 0, 'product' => 0, 'material' => 0, 'customer' => 0];
        if ($mapCounts !== false) {
            foreach ($mapCounts->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $t = (string) $row['entity_type'];
                $syncedByType[$t] = (int) $row['cnt'];
            }
        }

        $invCount = (int) ($this->pdo->query('SELECT COUNT(*) FROM integration_inventory_adjustments')->fetchColumn() ?: 0);
        $openConflicts = (int) ($this->pdo->query("SELECT COUNT(*) FROM integration_conflicts WHERE integration_key = 'lasercalc' AND resolution_status = 'open'")->fetchColumn() ?: 0);
        $pendingCosts = (int) ($this->pdo->query("SELECT COUNT(*) FROM integration_product_cost_proposals WHERE review_status = 'pending'")->fetchColumn() ?: 0);

        $connectionState = $this->deriveConnectionState(
            $cfg,
            $registeredCount,
            $onlineCount,
            (int) ($jobRow['pending_jobs'] ?? 0),
            (int) ($jobRow['failed_jobs'] ?? 0),
            $openConflicts
        );

        $recentActivity = $this->audit->queryAuditLogs(['page' => 1, 'perPage' => 12])['items'];

        return [
            'connectionState' => $connectionState,
            'isEnabled' => $cfg['isEnabled'],
            'syncPaused' => $cfg['syncPaused'],
            'apiVersion' => $cfg['apiVersion'],
            'serverTime' => gmdate('Y-m-d H:i:s') . 'Z',
            'counts' => [
                'registeredDevices' => $registeredCount,
                'activeDevices' => $activeCount,
                'onlineDevices' => $onlineCount,
                'pendingJobs' => (int) ($jobRow['pending_jobs'] ?? 0),
                'failedJobs' => (int) ($jobRow['failed_jobs'] ?? 0),
                'openConflicts' => $openConflicts,
                'pendingCostProposals' => $pendingCosts,
                'syncedOrders' => $syncedByType['order'],
                'syncedProducts' => $syncedByType['product'],
                'syncedInventoryRecords' => $invCount,
                'syncedCustomers' => $syncedByType['customer'],
            ],
            'lastSuccessAt' => $jobRow['last_success_at'] ?? null,
            'lastFailureAt' => $jobRow['last_failure_at'] ?? null,
            'recentActivity' => $recentActivity,
        ];
    }

    /**
     * Queues a manual or device-initiated synchronization job idempotently.
     *
     * @return array<string, mixed>
     */
    public function enqueueSyncJob(
        string $resourceType,
        string $direction,
        string $triggeredBy,
        ?int $userId,
        ?int $deviceId,
        ?string $idempotencyKey = null
    ): array {
        $allowedResources = ['products', 'orders', 'customers', 'inventory', 'production_status', 'financial', 'files', 'full'];
        $allowedDirs = ['pull', 'push', 'bidirectional'];
        $allowedTriggers = ['manual_admin', 'scheduled', 'device_request', 'retry'];

        if (!in_array($resourceType, $allowedResources, true)) {
            throw new InvalidArgumentException('نوع منبع همگام‌سازی نامعتبر است.');
        }
        if (!in_array($direction, $allowedDirs, true)) {
            throw new InvalidArgumentException('جهت همگام‌سازی نامعتبر است.');
        }
        if (!in_array($triggeredBy, $allowedTriggers, true)) {
            $triggeredBy = 'manual_admin';
        }

        $cfg = $this->settings->getSettings();
        if (!$cfg['isEnabled']) {
            throw new InvalidArgumentException('اتصال LaserCalc غیرفعال است.');
        }
        if ($cfg['syncPaused'] && $triggeredBy !== 'retry') {
            throw new InvalidArgumentException('همگام‌سازی موقتاً متوقف شده است. ابتدا آن را از سر بگیرید.');
        }

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = $this->pdo->prepare('SELECT * FROM integration_sync_jobs WHERE idempotency_key = :key LIMIT 1');
            $existing->execute([':key' => $idempotencyKey]);
            $row = $existing->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $this->formatJobRow($row);
            }
        }

        $jobUid = SecurityHelper::generateUid('lcjob');
        $stmt = $this->pdo->prepare(
            "INSERT INTO integration_sync_jobs
             (job_uid, integration_key, device_id, direction, resource_type, idempotency_key, status, triggered_by, triggered_by_user_id)
             VALUES
             (:uid, 'lasercalc', :device_id, :direction, :resource, :idem, 'pending', :triggered_by, :user_id)"
        );
        $stmt->execute([
            ':uid' => $jobUid,
            ':device_id' => $deviceId,
            ':direction' => $direction,
            ':resource' => $resourceType,
            ':idem' => $idempotencyKey !== '' ? $idempotencyKey : null,
            ':triggered_by' => $triggeredBy,
            ':user_id' => $userId,
        ]);

        $jobId = (int) $this->pdo->lastInsertId();
        $this->audit->logSync($jobId, $deviceId, $resourceType, $direction === 'bidirectional' ? 'system' : $direction, 'success', 'وظیفه همگام‌سازی در صف ثبت شد.');
        $this->audit->logAudit('sync.job_queued', 'وظیفه همگام‌سازی جدید ثبت شد.', 'info', 'success', $userId !== null ? 'admin' : 'device', $userId, $deviceId, 'sync_job', $jobUid);

        $row = $this->pdo->query("SELECT * FROM integration_sync_jobs WHERE id = {$jobId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        return $this->formatJobRow(is_array($row) ? $row : ['id' => $jobId, 'job_uid' => $jobUid, 'status' => 'pending']);
    }

    public function retryFailedJob(int $jobId, int $actorUserId, ?string $ip): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM integration_sync_jobs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new InvalidArgumentException('وظیفه همگام‌سازی یافت نشد.');
        }
        if ((string) $row['status'] !== 'failed' && (string) $row['status'] !== 'partial') {
            throw new InvalidArgumentException('فقط وظایف ناموفق یا ناقص قابل تلاش مجدد هستند.');
        }

        $this->pdo->prepare(
            "UPDATE integration_sync_jobs
             SET status = 'pending', error_message = NULL, next_retry_at = NULL, triggered_by = 'retry'
             WHERE id = :id"
        )->execute([':id' => $jobId]);

        $this->audit->logAudit('sync.job_retry', 'درخواست تلاش مجدد برای وظیفه همگام‌سازی ثبت شد.', 'info', 'success', 'admin', $actorUserId, $row['device_id'] !== null ? (int) $row['device_id'] : null, 'sync_job', (string) $row['job_uid'], $ip);
        $updated = $this->pdo->query("SELECT * FROM integration_sync_jobs WHERE id = {$jobId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        return $this->formatJobRow(is_array($updated) ? $updated : $row);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listSyncJobs(int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT j.*, d.device_name, d.device_uid
             FROM integration_sync_jobs j
             LEFT JOIN integration_devices d ON d.id = j.device_id
             WHERE j.integration_key = 'lasercalc'
             ORDER BY j.id DESC
             LIMIT :limit"
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $total = (int) ($this->pdo->query("SELECT COUNT(*) FROM integration_sync_jobs WHERE integration_key = 'lasercalc'")->fetchColumn() ?: 0);
        return [
            'items' => array_map(fn (array $r): array => $this->formatJobRow($r), $rows),
            'total' => $total,
        ];
    }

    /**
     * Updates incremental cursor after a device successfully pulls a page.
     */
    public function advanceCursor(int $deviceId, string $resourceType, string $cursorValue, int $recordsCount): void
    {
        $allowed = ['products', 'orders', 'customers', 'inventory', 'production_status', 'financial', 'files'];
        if (!in_array($resourceType, $allowed, true)) {
            throw new InvalidArgumentException('نوع منبع نامعتبر است.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO integration_sync_cursors
             (device_id, resource_type, cursor_value, last_server_timestamp, records_synced_total)
             VALUES (:device_id, :resource, :cursor, UTC_TIMESTAMP(), :cnt)
             ON DUPLICATE KEY UPDATE
               cursor_value = VALUES(cursor_value),
               last_server_timestamp = UTC_TIMESTAMP(),
               records_synced_total = records_synced_total + VALUES(records_synced_total)'
        );
        $stmt->execute([
            ':device_id' => $deviceId,
            ':resource' => $resourceType,
            ':cursor' => SecurityHelper::safeTruncate($cursorValue, 255),
            ':cnt' => max(0, $recordsCount),
        ]);

        $this->pdo->prepare(
            "UPDATE integration_devices SET last_sync_success_at = UTC_TIMESTAMP(), health_status = 'healthy', last_error_message = NULL WHERE id = :id"
        )->execute([':id' => $deviceId]);
    }

    /**
     * Records an idempotent product cost / suggested price proposal from LaserCalc.
     * NEVER overwrites the DENAVAND selling price.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function submitProductCostProposal(int $deviceId, array $payload, ?string $ip): array
    {
        $operationId = $this->requireOperationId($payload);
        $productId = SecurityHelper::safeTruncate((string) ($payload['productId'] ?? ''), 64);
        if ($productId === '') {
            throw new InvalidArgumentException('شناسه محصول (productId) الزامی است.');
        }

        // Reject attempts to sneak selling price overwrite fields directly.
        $existing = $this->pdo->prepare('SELECT * FROM integration_product_cost_proposals WHERE operation_id = :op LIMIT 1');
        $existing->execute([':op' => $operationId]);
        $prev = $existing->fetch(PDO::FETCH_ASSOC);
        if ($prev) {
            return ['id' => (int) $prev['id'], 'operationId' => $operationId, 'duplicate' => true, 'sellingPriceModified' => false];
        }

        $specs = is_array($payload['specs'] ?? null) ? SecurityHelper::redactForLog($payload['specs']) : null;
        $stmt = $this->pdo->prepare(
            'INSERT INTO integration_product_cost_proposals
             (operation_id, device_id, product_id, production_cost_toman, material_cost_toman, labor_cost_toman, suggested_price_toman, specs_json, notes)
             VALUES
             (:op, :device_id, :product_id, :prod_cost, :mat_cost, :labor_cost, :suggested, :specs, :notes)'
        );
        $stmt->execute([
            ':op' => $operationId,
            ':device_id' => $deviceId,
            ':product_id' => $productId,
            ':prod_cost' => $this->nullableUnsignedInt($payload['productionCostToman'] ?? null),
            ':mat_cost' => $this->nullableUnsignedInt($payload['materialCostToman'] ?? null),
            ':labor_cost' => $this->nullableUnsignedInt($payload['laborCostToman'] ?? null),
            ':suggested' => $this->nullableUnsignedInt($payload['suggestedPriceToman'] ?? null),
            ':specs' => $specs !== null ? json_encode($specs, JSON_UNESCAPED_UNICODE) : null,
            ':notes' => isset($payload['notes']) ? SecurityHelper::safeTruncate((string) $payload['notes'], 500) : null,
        ]);

        // Flag explicit conflict note if caller included a `sellingPrice` field.
        if (array_key_exists('sellingPrice', $payload) || array_key_exists('price', $payload)) {
            $this->createConflict(
                $deviceId,
                'product',
                $productId,
                'product_selling_price',
                'denavand_wins',
                ['note' => 'قیمت فروش سایت فقط توسط مدیر دِناوند قابل تغییر است.'],
                ['attemptedSuggestedValue' => $this->nullableUnsignedInt($payload['sellingPrice'] ?? $payload['price'] ?? null)]
            );
        }

        $id = (int) $this->pdo->lastInsertId();
        $this->audit->logAudit('product.cost_proposal', 'پیشنهاد بهای تولید برای بازبینی مدیر ثبت شد (بدون تغییر قیمت فروش).', 'info', 'success', 'device', null, $deviceId, 'product', $productId, $ip);

        return [
            'id' => $id,
            'operationId' => $operationId,
            'duplicate' => false,
            'sellingPriceModified' => false,
            'reviewStatus' => 'pending',
        ];
    }

    /**
     * Records an explicit, idempotent inventory adjustment or material consumption event.
     * Does NOT silently overwrite product quantities.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function submitInventoryAdjustment(int $deviceId, array $payload, ?string $ip): array
    {
        $cfg = $this->settings->getSettings();
        if (!$cfg['syncInventoryEnabled']) {
            throw new RuntimeException('همگام‌سازی موجودی غیرفعال است.', 403);
        }

        $operationId = $this->requireOperationId($payload);
        $entityKind = (string) ($payload['entityKind'] ?? 'product');
        if (!in_array($entityKind, ['product', 'material'], true)) {
            throw new InvalidArgumentException('نوع موجودیت (product/material) نامعتبر است.');
        }

        $entityRef = SecurityHelper::safeTruncate((string) ($payload['entityRef'] ?? ''), 64);
        $reason = SecurityHelper::safeTruncate((string) ($payload['reason'] ?? ''), 255);
        $unit = SecurityHelper::safeTruncate((string) ($payload['unit'] ?? 'unit'), 24);
        $delta = $payload['quantityDelta'] ?? null;

        if ($entityRef === '' || $reason === '' || !is_numeric($delta) || (float) $delta == 0.0) {
            throw new InvalidArgumentException('شناسه کالا/متریال، مقدار تغییر (غیرصفر) و دلیل تغییر الزامی هستند.');
        }

        $existing = $this->pdo->prepare('SELECT * FROM integration_inventory_adjustments WHERE operation_id = :op LIMIT 1');
        $existing->execute([':op' => $operationId]);
        $prev = $existing->fetch(PDO::FETCH_ASSOC);
        if ($prev) {
            return ['id' => (int) $prev['id'], 'operationId' => $operationId, 'duplicate' => true, 'appliedStatus' => (string) $prev['applied_status']];
        }

        $srcTs = $this->nullableUtcDatetime($payload['sourceTimestamp'] ?? null);
        $stmt = $this->pdo->prepare(
            'INSERT INTO integration_inventory_adjustments
             (operation_id, device_id, entity_kind, entity_ref, quantity_delta, unit, reason, applied_status, source_timestamp)
             VALUES
             (:op, :device_id, :kind, :ref, :delta, :unit, :reason, \'pending_review\', :src_ts)'
        );
        $stmt->execute([
            ':op' => $operationId,
            ':device_id' => $deviceId,
            ':kind' => $entityKind,
            ':ref' => $entityRef,
            ':delta' => round((float) $delta, 3),
            ':unit' => $unit !== '' ? $unit : 'unit',
            ':reason' => $reason,
            ':src_ts' => $srcTs,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $this->audit->logAudit('inventory.adjustment_recorded', 'تغییر موجودی/مصرف متریال برای بررسی و اعمال ثبت شد.', 'info', 'success', 'device', null, $deviceId, $entityKind, $entityRef, $ip, null, ['operationId' => $operationId, 'quantityDelta' => round((float) $delta, 3), 'unit' => $unit]);

        return [
            'id' => $id,
            'operationId' => $operationId,
            'duplicate' => false,
            'appliedStatus' => 'pending_review',
        ];
    }

    /**
     * Records a production progress update using server-side status mapping.
     * NEVER modifies payment_status, refund_status, or paid amounts.
     *
     * @param array<string, mixed> $payload
     * @param callable(string, string, ?int, ?string, int, ?string): bool|null $applyOrderProductionStatus
     * @return array<string, mixed>
     */
    public function submitProductionUpdate(
        int $deviceId,
        array $payload,
        ?string $ip,
        ?callable $applyOrderProductionStatus = null
    ): array {
        $cfg = $this->settings->getSettings();
        if (!$cfg['syncProductionStatusEnabled']) {
            throw new RuntimeException('همگام‌سازی وضعیت تولید غیرفعال است.', 403);
        }

        $operationId = $this->requireOperationId($payload);
        $orderId = SecurityHelper::safeTruncate((string) ($payload['orderId'] ?? ''), 64);
        $lcStatus = preg_replace('/[^a-z0-9_]/', '', strtolower(trim((string) ($payload['productionStatus'] ?? '')))) ?? '';
        if ($orderId === '' || $lcStatus === '') {
            throw new InvalidArgumentException('شناسه سفارش و وضعیت تولید الزامی هستند.');
        }

        // Explicitly block any attempt to modify financial/payment fields.
        if (array_key_exists('paymentStatus', $payload) || array_key_exists('refundStatus', $payload) || array_key_exists('paidAmount', $payload)) {
            $this->audit->logAudit('order.payment_override_blocked', 'تلاش تغییر وضعیت پرداخت از سمت LaserCalc مسدود شد.', 'security', 'blocked', 'device', null, $deviceId, 'order', $orderId, $ip);
            $this->createConflict($deviceId, 'order', $orderId, 'payment_status', 'denavand_wins', ['note' => 'وضعیت پرداخت فقط توسط دِناوند تعیین می‌شود.'], ['blocked' => true]);
            throw new RuntimeException('تغییر وضعیت پرداخت یا بازپرداخت از طریق API کارگاهی مجاز نیست.', 403);
        }

        $existing = $this->pdo->prepare('SELECT * FROM integration_production_updates WHERE operation_id = :op LIMIT 1');
        $existing->execute([':op' => $operationId]);
        $prev = $existing->fetch(PDO::FETCH_ASSOC);
        if ($prev) {
            return ['id' => (int) $prev['id'], 'operationId' => $operationId, 'duplicate' => true, 'mappedOrderStatus' => $prev['mapped_order_status']];
        }

        $map = is_array($cfg['statusMapping'] ?? null) ? $cfg['statusMapping'] : [];
        $mapped = isset($map[$lcStatus]) ? (string) $map[$lcStatus] : null;
        $progress = isset($payload['progressPercent']) && is_numeric($payload['progressPercent'])
            ? max(0, min(100, (int) $payload['progressPercent']))
            : null;
        $note = isset($payload['workshopNote']) ? SecurityHelper::safeTruncate((string) $payload['workshopNote'], 500) : null;
        $srcTs = $this->nullableUtcDatetime($payload['sourceTimestamp'] ?? null);

        $applied = false;
        if ($mapped !== null && $applyOrderProductionStatus !== null) {
            $applied = (bool) $applyOrderProductionStatus($orderId, $mapped, $progress, $note);
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO integration_production_updates
             (operation_id, device_id, order_id, lasercalc_status, mapped_order_status, progress_percent, workshop_note, applied_to_order, source_timestamp)
             VALUES
             (:op, :device_id, :order_id, :lc_status, :mapped, :progress, :note, :applied, :src_ts)'
        );
        $stmt->execute([
            ':op' => $operationId,
            ':device_id' => $deviceId,
            ':order_id' => $orderId,
            ':lc_status' => $lcStatus,
            ':mapped' => $mapped,
            ':progress' => $progress,
            ':note' => $note,
            ':applied' => $applied ? 1 : 0,
            ':src_ts' => $srcTs,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $this->audit->logAudit('order.production_updated', 'وضعیت تولید سفارش از LaserCalc دریافت شد.', 'info', 'success', 'device', null, $deviceId, 'order', $orderId, $ip, null, ['productionStatus' => $lcStatus, 'mappedOrderStatus' => $mapped, 'applied' => $applied]);

        return [
            'id' => $id,
            'operationId' => $operationId,
            'duplicate' => false,
            'lasercalcStatus' => $lcStatus,
            'mappedOrderStatus' => $mapped,
            'appliedToOrder' => $applied,
        ];
    }

    /**
     * Records a workshop cost/expense entry (strictly separate from customer payments).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function submitWorkshopFinancialEntry(int $deviceId, array $payload, ?string $ip): array
    {
        $cfg = $this->settings->getSettings();
        if (!$cfg['syncFinancialEnabled']) {
            throw new RuntimeException('همگام‌سازی گزارش‌های مالی غیرفعال است.', 403);
        }

        $operationId = $this->requireOperationId($payload);
        $entryType = (string) ($payload['entryType'] ?? '');
        if (!in_array($entryType, ['production_cost', 'material_cost', 'workshop_expense'], true)) {
            throw new InvalidArgumentException('نوع رکورد مالی کارگاه نامعتبر است.');
        }

        $amount = $this->nullableUnsignedInt($payload['amountToman'] ?? null);
        $description = SecurityHelper::safeTruncate((string) ($payload['description'] ?? ''), 300);
        $entryDate = (string) ($payload['entryDate'] ?? gmdate('Y-m-d'));
        if ($amount === null || $description === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) {
            throw new InvalidArgumentException('مبلغ، شرح و تاریخ معتبر (YYYY-MM-DD) الزامی هستند.');
        }

        $existing = $this->pdo->prepare('SELECT id FROM integration_workshop_financials WHERE operation_id = :op LIMIT 1');
        $existing->execute([':op' => $operationId]);
        $prevId = $existing->fetchColumn();
        if ($prevId !== false) {
            return ['id' => (int) $prevId, 'operationId' => $operationId, 'duplicate' => true];
        }

        $meta = is_array($payload['meta'] ?? null) ? SecurityHelper::redactForLog($payload['meta']) : null;
        $stmt = $this->pdo->prepare(
            'INSERT INTO integration_workshop_financials
             (operation_id, device_id, entry_type, order_id, product_id, amount_toman, description, entry_date, meta_json)
             VALUES
             (:op, :device_id, :type, :order_id, :product_id, :amount, :desc, :date, :meta)'
        );
        $stmt->execute([
            ':op' => $operationId,
            ':device_id' => $deviceId,
            ':type' => $entryType,
            ':order_id' => isset($payload['orderId']) ? SecurityHelper::safeTruncate((string) $payload['orderId'], 64) : null,
            ':product_id' => isset($payload['productId']) ? SecurityHelper::safeTruncate((string) $payload['productId'], 64) : null,
            ':amount' => $amount,
            ':desc' => $description,
            ':date' => $entryDate,
            ':meta' => $meta !== null ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $this->audit->logAudit('financial.workshop_entry', 'هزینه/بهای تولید کارگاهی ثبت شد.', 'info', 'success', 'device', null, $deviceId, 'financial', (string) $id, $ip);
        return ['id' => $id, 'operationId' => $operationId, 'duplicate' => false];
    }

    /**
     * Builds a combined financial summary keeping DENAVAND payments and LaserCalc costs separate.
     *
     * @param callable(): array<string, mixed>|null $denavandSalesSummaryProvider
     * @return array<string, mixed>
     */
    public function getFinancialSummary(?callable $denavandSalesSummaryProvider = null): array
    {
        $rows = $this->pdo->query(
            'SELECT entry_type, COUNT(*) AS cnt, COALESCE(SUM(amount_toman), 0) AS total_toman
             FROM integration_workshop_financials
             GROUP BY entry_type'
        );
        $workshop = ['production_cost' => 0, 'material_cost' => 0, 'workshop_expense' => 0];
        if ($rows !== false) {
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $workshop[(string) $r['entry_type']] = (int) $r['total_toman'];
            }
        }

        $totalWorkshopCost = $workshop['production_cost'] + $workshop['material_cost'] + $workshop['workshop_expense'];
        $onlineSales = $denavandSalesSummaryProvider !== null ? $denavandSalesSummaryProvider() : null;
        $confirmedRevenue = is_array($onlineSales) && isset($onlineSales['confirmedRevenueToman'])
            ? (int) $onlineSales['confirmedRevenueToman']
            : null;

        return [
            'authoritativeSources' => [
                'onlineSalesAndPayments' => 'DENAVAND',
                'workshopCostsAndExpenses' => 'LaserCalc',
            ],
            'workshopCosts' => [
                'productionCostToman' => $workshop['production_cost'],
                'materialCostToman' => $workshop['material_cost'],
                'workshopExpenseToman' => $workshop['workshop_expense'],
                'totalWorkshopCostToman' => $totalWorkshopCost,
            ],
            'onlineSales' => $onlineSales,
            'estimatedGrossProfitToman' => $confirmedRevenue !== null ? ($confirmedRevenue - $totalWorkshopCost) : null,
        ];
    }

    public function listInventoryAdjustments(string $status='pending_review',int $limit=50): array
    {
        $allowed=['pending_review','applied','rejected','all'];if(!in_array($status,$allowed,true))$status='pending_review';$limit=max(1,min(100,$limit));
        $where=$status==='all'?'':'WHERE a.applied_status=?';
        $q=$this->pdo->prepare("SELECT a.*,d.device_name FROM integration_inventory_adjustments a LEFT JOIN integration_devices d ON d.id=a.device_id $where ORDER BY a.server_received_at DESC,a.id DESC LIMIT ?");
        $params=[];if($status!=='all')$params[]=$status;foreach($params as $i=>$v)$q->bindValue($i+1,$v);$q->bindValue(count($params)+1,$limit,PDO::PARAM_INT);$q->execute();
        return array_map(static fn($r)=>['id'=>(int)$r['id'],'operationId'=>$r['operation_id'],'deviceId'=>(int)$r['device_id'],'deviceName'=>$r['device_name'],'entityKind'=>$r['entity_kind'],'entityRef'=>$r['entity_ref'],'quantityDelta'=>(float)$r['quantity_delta'],'unit'=>$r['unit'],'reason'=>$r['reason'],'status'=>$r['applied_status'],'previousQuantity'=>$r['previous_qty']!==null?(float)$r['previous_qty']:null,'resultingQuantity'=>$r['resulting_qty']!==null?(float)$r['resulting_qty']:null,'createdAt'=>$r['server_received_at'],'appliedAt'=>$r['applied_at']],$q->fetchAll(PDO::FETCH_ASSOC)?:[]);
    }

    public function reviewInventoryAdjustment(int $adjustmentId,string $decision,int $actorUserId,?string $ip,?string $note=null): array
    {
        if(!in_array($decision,['apply','reject'],true))throw new InvalidArgumentException('تصمیم بررسی موجودی معتبر نیست.');
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT * FROM integration_inventory_adjustments WHERE id=? FOR UPDATE');$q->execute([$adjustmentId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new RuntimeException('درخواست تغییر موجودی یافت نشد.',404);
            if($row['applied_status']!=='pending_review')throw new RuntimeException('این درخواست قبلاً بررسی شده است.',409);
            $previous=null;$resulting=null;
            if($decision==='apply'){
                if($row['entity_kind']!=='product')throw new RuntimeException('موجودی متریال هنوز در پایگاه‌داده فروشگاه تعریف نشده و قابل اعمال خودکار نیست.',409);
                $delta=(float)$row['quantity_delta'];if(floor($delta)!==$delta)throw new InvalidArgumentException('تغییر موجودی محصول باید عدد صحیح باشد.');
                $product=$this->pdo->prepare('SELECT stock FROM products WHERE id=? AND is_active=1 AND deleted_at IS NULL FOR UPDATE');$product->execute([(string)$row['entity_ref']]);$stock=$product->fetchColumn();
                if($stock===false)throw new RuntimeException('محصول مربوط به تغییر موجودی یافت نشد.',404);
                $previous=(int)$stock;$resulting=$previous+(int)$delta;if($resulting<0||$resulting>4294967295)throw new RuntimeException('موجودی جدید خارج از محدوده مجاز است.',409);
                $this->pdo->prepare('UPDATE products SET stock=?,version=version+1 WHERE id=?')->execute([$resulting,(string)$row['entity_ref']]);
            }
            $status=$decision==='apply'?'applied':'rejected';
            $this->pdo->prepare('UPDATE integration_inventory_adjustments SET applied_status=?,previous_qty=?,resulting_qty=?,applied_by_user_id=?,applied_at=UTC_TIMESTAMP() WHERE id=?')->execute([$status,$previous,$resulting,$actorUserId,$adjustmentId]);
            $this->audit->logAudit('lasercalc.inventory_adjustment_reviewed','درخواست تغییر موجودی کارگاه بررسی شد.','info','success','admin',$actorUserId,null,(string)$row['entity_kind'],(string)$row['entity_ref'],$ip,null,['adjustmentId'=>$adjustmentId,'decision'=>$decision,'previous'=>$previous,'resulting'=>$resulting,'note'=>SecurityHelper::safeTruncate((string)$note,250)]);
            $this->pdo->commit();return ['id'=>$adjustmentId,'status'=>$status,'previousQuantity'=>$previous,'resultingQuantity'=>$resulting];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function listCostProposals(string $status='pending',int $limit=50): array
    {
        $allowed=['pending','reviewed','archived','all'];if(!in_array($status,$allowed,true))$status='pending';$limit=max(1,min(100,$limit));
        $where=$status==='all'?'':'WHERE cp.review_status=?';
        $q=$this->pdo->prepare("SELECT cp.*,p.title product_title,d.device_name FROM integration_product_cost_proposals cp LEFT JOIN products p ON p.id=cp.product_id LEFT JOIN integration_devices d ON d.id=cp.device_id $where ORDER BY cp.created_at DESC,cp.id DESC LIMIT ?");
        if($status!=='all')$q->bindValue(1,$status);$q->bindValue($status==='all'?1:2,$limit,PDO::PARAM_INT);$q->execute();
        return array_map(static fn($r)=>['id'=>(int)$r['id'],'operationId'=>$r['operation_id'],'deviceId'=>(int)$r['device_id'],'deviceName'=>$r['device_name'],'productId'=>$r['product_id'],'productTitle'=>$r['product_title'],'productionCostToman'=>$r['production_cost_toman']!==null?(int)$r['production_cost_toman']:null,'materialCostToman'=>$r['material_cost_toman']!==null?(int)$r['material_cost_toman']:null,'laborCostToman'=>$r['labor_cost_toman']!==null?(int)$r['labor_cost_toman']:null,'suggestedPriceToman'=>$r['suggested_price_toman']!==null?(int)$r['suggested_price_toman']:null,'specs'=>json_decode((string)($r['specs_json']??'{}'),true)?:[],'notes'=>$r['notes'],'status'=>$r['review_status'],'createdAt'=>$r['created_at'],'reviewedAt'=>$r['reviewed_at']],$q->fetchAll(PDO::FETCH_ASSOC)?:[]);
    }

    public function reviewCostProposal(int $proposalId,string $decision,int $actorUserId,?string $ip,?string $note=null): void
    {
        if(!in_array($decision,['reviewed','archived'],true))throw new InvalidArgumentException('تصمیم بررسی پیشنهاد هزینه معتبر نیست.');
        $q=$this->pdo->prepare("UPDATE integration_product_cost_proposals SET review_status=?,reviewed_by_user_id=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND review_status='pending'");$q->execute([$decision,$actorUserId,$proposalId]);
        if($q->rowCount()!==1)throw new RuntimeException('پیشنهاد هزینه یافت نشد یا قبلاً بررسی شده است.',409);
        $this->audit->logAudit('lasercalc.cost_proposal_reviewed','پیشنهاد هزینه تولید LaserCalc بررسی شد؛ قیمت فروش دِناوند تغییر نکرد.','info','success','user',$actorUserId,null,'cost_proposal',(string)$proposalId,$ip,null,['decision'=>$decision,'note'=>SecurityHelper::safeTruncate((string)$note,250)]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listConflicts(string $status = 'open', int $limit = 50): array
    {
        $allowed = ['open', 'resolved_denavand', 'resolved_lasercalc', 'resolved_custom', 'dismissed', 'all'];
        if (!in_array($status, $allowed, true)) {
            $status = 'open';
        }
        $limit = max(1, min(100, $limit));

        if ($status === 'all') {
            $stmt = $this->pdo->prepare("SELECT * FROM integration_conflicts WHERE integration_key = 'lasercalc' ORDER BY id DESC LIMIT :limit");
        } else {
            $stmt = $this->pdo->prepare("SELECT * FROM integration_conflicts WHERE integration_key = 'lasercalc' AND resolution_status = :status ORDER BY id DESC LIMIT :limit");
            $stmt->bindValue(':status', $status);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'conflictUid' => (string) $r['conflict_uid'],
            'deviceId' => $r['device_id'] !== null ? (int) $r['device_id'] : null,
            'entityType' => (string) $r['entity_type'],
            'entityId' => (string) $r['entity_id'],
            'fieldName' => (string) $r['field_name'],
            'policyApplied' => (string) $r['policy_applied'],
            'denavandValue' => $r['denavand_value_json'] ? json_decode((string) $r['denavand_value_json'], true) : null,
            'lasercalcValue' => $r['lasercalc_value_json'] ? json_decode((string) $r['lasercalc_value_json'], true) : null,
            'resolutionStatus' => (string) $r['resolution_status'],
            'resolutionNote' => $r['resolution_note'],
            'createdAt' => $r['created_at'],
            'resolvedAt' => $r['resolved_at'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function resolveConflict(int $conflictId, string $resolution, int $actorUserId, ?string $ip, ?string $note = null): void
    {
        $allowed = ['resolved_denavand', 'resolved_lasercalc', 'dismissed'];
        if (!in_array($resolution, $allowed, true)) {
            throw new InvalidArgumentException('روش حل تعارض نامعتبر است.');
        }

        $stmt = $this->pdo->prepare('SELECT * FROM integration_conflicts WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $conflictId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new InvalidArgumentException('رکورد تعارض یافت نشد.');
        }

        // Enforce DENAVAND authority even during manual conflict resolution.
        $lockedFields = ['product_selling_price', 'product_publication', 'payment_status', 'refund_status', 'customer_credentials'];
        if ($resolution === 'resolved_lasercalc' && in_array((string) $row['field_name'], $lockedFields, true)) {
            throw new RuntimeException('این فیلد منحصراً تحت کنترل دِناوند است و مقدار LaserCalc قابل اعمال نیست.', 403);
        }

        $this->pdo->prepare(
            'UPDATE integration_conflicts
             SET resolution_status = :status, resolved_by_user_id = :actor, resolved_at = UTC_TIMESTAMP(), resolution_note = :note
             WHERE id = :id'
        )->execute([
            ':status' => $resolution,
            ':actor' => $actorUserId,
            ':note' => $note !== null ? SecurityHelper::safeTruncate($note, 300) : null,
            ':id' => $conflictId,
        ]);

        $this->audit->logAudit('conflict.resolved', 'تعارض همگام‌سازی توسط مدیر تعیین تکلیف شد.', 'info', 'success', 'admin', $actorUserId, $row['device_id'] !== null ? (int) $row['device_id'] : null, (string) $row['entity_type'], (string) $row['entity_id'], $ip, null, ['resolution' => $resolution]);
    }

    /**
     * Minimizes customer records strictly for workshop operations — NEVER exposes credentials/OTPs/tokens.
     *
     * @param array<string, mixed> $rawCustomer
     * @return array<string, mixed>
     */
    public static function minimizeCustomerForWorkshop(array $rawCustomer): array
    {
        return [
            'id' => (string) ($rawCustomer['id'] ?? ''),
            'fullName' => SecurityHelper::safeTruncate((string) ($rawCustomer['fullName'] ?? $rawCustomer['name'] ?? ''), 120),
            'city' => SecurityHelper::safeTruncate((string) ($rawCustomer['city'] ?? ''), 60),
            'province' => SecurityHelper::safeTruncate((string) ($rawCustomer['province'] ?? ''), 60),
            'phoneForShipping' => isset($rawCustomer['phone']) ? SecurityHelper::safeTruncate((string) $rawCustomer['phone'], 20) : null,
            'updatedAt' => $rawCustomer['updatedAt'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed>|null $denavandValue
     * @param array<string, mixed>|null $lasercalcValue
     */
    private function createConflict(
        int $deviceId,
        string $entityType,
        string $entityId,
        string $fieldName,
        string $policy,
        ?array $denavandValue,
        ?array $lasercalcValue
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO integration_conflicts
             (conflict_uid, integration_key, device_id, entity_type, entity_id, field_name, policy_applied, denavand_value_json, lasercalc_value_json)
             VALUES
             (:uid, 'lasercalc', :device_id, :entity_type, :entity_id, :field, :policy, :dv, :lv)"
        );
        $stmt->execute([
            ':uid' => SecurityHelper::generateUid('lccnf'),
            ':device_id' => $deviceId,
            ':entity_type' => $entityType,
            ':entity_id' => $entityId,
            ':field' => $fieldName,
            ':policy' => $policy,
            ':dv' => $denavandValue !== null ? json_encode($denavandValue, JSON_UNESCAPED_UNICODE) : null,
            ':lv' => $lasercalcValue !== null ? json_encode($lasercalcValue, JSON_UNESCAPED_UNICODE) : null,
        ]);
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function deriveConnectionState(
        array $cfg,
        int $registeredCount,
        int $onlineCount,
        int $pendingJobs,
        int $failedJobs,
        int $openConflicts
    ): string {
        if (!$cfg['isEnabled']) {
            return $registeredCount === 0 ? 'not_configured' : 'disabled';
        }
        if ($registeredCount === 0) {
            return 'not_connected';
        }
        if ($onlineCount === 0) {
            return $failedJobs > 0 ? 'error' : 'not_connected';
        }
        if ($pendingJobs > 0) {
            return 'synchronizing';
        }
        if ($failedJobs > 0 || $openConflicts > 0) {
            return 'warning';
        }
        return 'connected';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requireOperationId(array $payload): string
    {
        $opId = trim((string) ($payload['operationId'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._\-:]{8,128}$/', $opId)) {
            throw new InvalidArgumentException('شناسه یکتای عملیات (operationId) معتبر نیست.');
        }
        return $opId;
    }

    private function nullableUnsignedInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (int) $value < 0) {
            throw new InvalidArgumentException('مقدار عددی نامعتبر است.');
        }
        return (int) $value;
    }

    private function nullableUtcDatetime(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $ts = strtotime($value);
        return $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : null;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function formatJobRow(array $r): array
    {
        return [
            'id' => (int) ($r['id'] ?? 0),
            'jobUid' => (string) ($r['job_uid'] ?? ''),
            'deviceId' => isset($r['device_id']) && $r['device_id'] !== null ? (int) $r['device_id'] : null,
            'deviceName' => $r['device_name'] ?? null,
            'direction' => (string) ($r['direction'] ?? 'bidirectional'),
            'resourceType' => (string) ($r['resource_type'] ?? 'full'),
            'status' => (string) ($r['status'] ?? 'pending'),
            'attemptCount' => (int) ($r['attempt_count'] ?? 0),
            'recordsProcessed' => (int) ($r['records_processed'] ?? 0),
            'recordsFailed' => (int) ($r['records_failed'] ?? 0),
            'conflictCount' => (int) ($r['conflict_count'] ?? 0),
            'triggeredBy' => (string) ($r['triggered_by'] ?? 'manual_admin'),
            'errorMessage' => $r['error_message'] ?? null,
            'startedAt' => $r['started_at'] ?? null,
            'finishedAt' => $r['finished_at'] ?? null,
            'createdAt' => $r['created_at'] ?? null,
        ];
    }
}
