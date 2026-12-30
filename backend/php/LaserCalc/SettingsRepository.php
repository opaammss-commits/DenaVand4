<?php
declare(strict_types=1);

namespace Denavand\LaserCalc;

use InvalidArgumentException;
use PDO;

/**
 * Server-side singleton configuration repository for DENAVAND × LaserCalc.
 * Enforces authoritative boundaries (e.g., selling price, payments, and customer auth
 * always remain `denavand_wins`).
 */
final class SettingsRepository
{
    /** @var array<int, string> */
    private const IMMUTABLE_DENAVAND_POLICIES = [
        'product_selling_price',
        'product_publication',
        'payment_status',
        'refund_status',
        'customer_credentials',
    ];

    /** @var array<int, string> */
    private const ALLOWED_FILE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'dxf'];

    public function __construct(
        private PDO $pdo,
        private AuditLogger $audit
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        $stmt = $this->pdo->query("SELECT * FROM integration_settings WHERE id = 1 LIMIT 1");
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        if (!$row) {
            return $this->defaultSettings();
        }

        $allowedTypes = json_decode((string) ($row['allowed_file_types'] ?? '[]'), true);
        $policies = json_decode((string) ($row['conflict_policies_json'] ?? '{}'), true);
        $statusMap = json_decode((string) ($row['status_mapping_json'] ?? '{}'), true);

        return [
            'integrationKey' => (string) $row['integration_key'],
            'isEnabled' => (bool) $row['is_enabled'],
            'apiVersion' => (string) $row['api_version'],
            'registrationPolicy' => (string) $row['registration_policy'],
            'pairingCodeTtlMinutes' => (int) $row['pairing_code_ttl_minutes'],
            'accessTokenTtlMinutes' => (int) $row['access_token_ttl_minutes'],
            'refreshTokenTtlDays' => (int) $row['refresh_token_ttl_days'],
            'maxFileSizeMb' => (int) $row['max_file_size_mb'],
            'allowedFileTypes' => is_array($allowedTypes) ? array_values(array_intersect($allowedTypes, self::ALLOWED_FILE_EXTENSIONS)) : ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'dxf'],
            'logRetentionDays' => (int) $row['log_retention_days'],
            'syncAutoEnabled' => (bool) $row['sync_auto_enabled'],
            'syncPaused' => (bool) $row['sync_paused'],
            'syncIntervalMinutes' => (int) $row['sync_interval_minutes'],
            'syncProductsEnabled' => (bool) $row['sync_products_enabled'],
            'syncOrdersEnabled' => (bool) $row['sync_orders_enabled'],
            'syncCustomersEnabled' => (bool) $row['sync_customers_enabled'],
            'syncInventoryEnabled' => (bool) $row['sync_inventory_enabled'],
            'syncProductionStatusEnabled' => (bool) $row['sync_production_status_enabled'],
            'syncFinancialEnabled' => (bool) $row['sync_financial_enabled'],
            'syncFilesEnabled' => (bool) $row['sync_files_enabled'],
            'conflictPolicyDefault' => (string) $row['conflict_policy_default'],
            'conflictPolicies' => $this->enforceAuthoritativePolicies(is_array($policies) ? $policies : []),
            'statusMapping' => is_array($statusMap) ? $statusMap : $this->defaultStatusMapping(),
            'updatedAt' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateSettings(array $input, int $actorUserId, ?string $ip): array
    {
        $current = $this->getSettings();

        $regPolicy = (string) ($input['registrationPolicy'] ?? $current['registrationPolicy']);
        if (!in_array($regPolicy, ['pairing_code_only', 'disabled'], true)) {
            throw new InvalidArgumentException('سیاست ثبت دستگاه نامعتبر است.');
        }

        $conflictDefault = (string) ($input['conflictPolicyDefault'] ?? $current['conflictPolicyDefault']);
        if (!in_array($conflictDefault, ['denavand_wins', 'lasercalc_wins', 'manual_review'], true)) {
            throw new InvalidArgumentException('سیاست پیش‌فرض حل تعارض نامعتبر است.');
        }

        $pairingTtl = max(2, min(30, (int) ($input['pairingCodeTtlMinutes'] ?? $current['pairingCodeTtlMinutes'])));
        $accessTtl = max(10, min(1440, (int) ($input['accessTokenTtlMinutes'] ?? $current['accessTokenTtlMinutes'])));
        $refreshTtl = max(1, min(90, (int) ($input['refreshTokenTtlDays'] ?? $current['refreshTokenTtlDays'])));
        $maxFileMb = max(1, min(50, (int) ($input['maxFileSizeMb'] ?? $current['maxFileSizeMb'])));
        $retentionDays = max(7, min(730, (int) ($input['logRetentionDays'] ?? $current['logRetentionDays'])));
        $syncInterval = max(1, min(1440, (int) ($input['syncIntervalMinutes'] ?? $current['syncIntervalMinutes'])));

        $rawTypes = is_array($input['allowedFileTypes'] ?? null) ? $input['allowedFileTypes'] : $current['allowedFileTypes'];
        $cleanTypes = [];
        foreach ($rawTypes as $ext) {
            $e = strtolower(trim((string) $ext));
            if (in_array($e, self::ALLOWED_FILE_EXTENSIONS, true) && !in_array($e, $cleanTypes, true)) {
                $cleanTypes[] = $e;
            }
        }
        if ($cleanTypes === []) {
            throw new InvalidArgumentException('حداقل یک پسوند مجاز برای انتقال فایل باید انتخاب شود.');
        }

        $policies = is_array($input['conflictPolicies'] ?? null) ? $input['conflictPolicies'] : $current['conflictPolicies'];
        $safePolicies = $this->enforceAuthoritativePolicies($policies);

        $rawStatusMap = is_array($input['statusMapping'] ?? null) ? $input['statusMapping'] : $current['statusMapping'];
        $safeStatusMap = $this->sanitizeStatusMapping($rawStatusMap);

        $stmt = $this->pdo->prepare(
            'UPDATE integration_settings SET
               is_enabled = :is_enabled,
               registration_policy = :registration_policy,
               pairing_code_ttl_minutes = :pairing_ttl,
               access_token_ttl_minutes = :access_ttl,
               refresh_token_ttl_days = :refresh_ttl,
               max_file_size_mb = :max_file_mb,
               allowed_file_types = :allowed_types,
               log_retention_days = :retention_days,
               sync_auto_enabled = :sync_auto,
               sync_paused = :sync_paused,
               sync_interval_minutes = :sync_interval,
               sync_products_enabled = :sync_products,
               sync_orders_enabled = :sync_orders,
               sync_customers_enabled = :sync_customers,
               sync_inventory_enabled = :sync_inventory,
               sync_production_status_enabled = :sync_prod_status,
               sync_financial_enabled = :sync_financial,
               sync_files_enabled = :sync_files,
               conflict_policy_default = :conflict_default,
               conflict_policies_json = :conflict_policies,
               status_mapping_json = :status_mapping,
               updated_by = :updated_by
             WHERE id = 1'
        );

        $stmt->execute([
            ':is_enabled' => isset($input['isEnabled']) ? ($input['isEnabled'] ? 1 : 0) : ($current['isEnabled'] ? 1 : 0),
            ':registration_policy' => $regPolicy,
            ':pairing_ttl' => $pairingTtl,
            ':access_ttl' => $accessTtl,
            ':refresh_ttl' => $refreshTtl,
            ':max_file_mb' => $maxFileMb,
            ':allowed_types' => json_encode($cleanTypes, JSON_UNESCAPED_UNICODE),
            ':retention_days' => $retentionDays,
            ':sync_auto' => isset($input['syncAutoEnabled']) ? ($input['syncAutoEnabled'] ? 1 : 0) : ($current['syncAutoEnabled'] ? 1 : 0),
            ':sync_paused' => isset($input['syncPaused']) ? ($input['syncPaused'] ? 1 : 0) : ($current['syncPaused'] ? 1 : 0),
            ':sync_interval' => $syncInterval,
            ':sync_products' => isset($input['syncProductsEnabled']) ? ($input['syncProductsEnabled'] ? 1 : 0) : ($current['syncProductsEnabled'] ? 1 : 0),
            ':sync_orders' => isset($input['syncOrdersEnabled']) ? ($input['syncOrdersEnabled'] ? 1 : 0) : ($current['syncOrdersEnabled'] ? 1 : 0),
            ':sync_customers' => isset($input['syncCustomersEnabled']) ? ($input['syncCustomersEnabled'] ? 1 : 0) : ($current['syncCustomersEnabled'] ? 1 : 0),
            ':sync_inventory' => isset($input['syncInventoryEnabled']) ? ($input['syncInventoryEnabled'] ? 1 : 0) : ($current['syncInventoryEnabled'] ? 1 : 0),
            ':sync_prod_status' => isset($input['syncProductionStatusEnabled']) ? ($input['syncProductionStatusEnabled'] ? 1 : 0) : ($current['syncProductionStatusEnabled'] ? 1 : 0),
            ':sync_financial' => isset($input['syncFinancialEnabled']) ? ($input['syncFinancialEnabled'] ? 1 : 0) : ($current['syncFinancialEnabled'] ? 1 : 0),
            ':sync_files' => isset($input['syncFilesEnabled']) ? ($input['syncFilesEnabled'] ? 1 : 0) : ($current['syncFilesEnabled'] ? 1 : 0),
            ':conflict_default' => $conflictDefault,
            ':conflict_policies' => json_encode($safePolicies, JSON_UNESCAPED_UNICODE),
            ':status_mapping' => json_encode($safeStatusMap, JSON_UNESCAPED_UNICODE),
            ':updated_by' => $actorUserId,
        ]);

        $this->audit->logAudit(
            'settings.updated',
            'تنظیمات اتصال LaserCalc توسط مدیر به‌روزرسانی شد.',
            'info',
            'success',
            'admin',
            $actorUserId,
            null,
            'settings',
            'lasercalc',
            $ip,
            null,
            [
                'isEnabled' => isset($input['isEnabled']) ? (bool) $input['isEnabled'] : $current['isEnabled'],
                'syncPaused' => isset($input['syncPaused']) ? (bool) $input['syncPaused'] : $current['syncPaused'],
            ]
        );

        return $this->getSettings();
    }

    /**
     * Prevents LaserCalc or admin misconfiguration from overriding DENAVAND-authoritative fields.
     *
     * @param array<string, mixed> $policies
     * @return array<string, string>
     */
    public function enforceAuthoritativePolicies(array $policies): array
    {
        $allowedValues = ['denavand_wins', 'lasercalc_wins', 'manual_review'];
        $out = [];
        foreach ($policies as $k => $v) {
            $key = SecurityHelper::safeTruncate((string) $k, 64);
            $val = (string) $v;
            if (in_array($val, $allowedValues, true)) {
                $out[$key] = $val;
            }
        }
        foreach (self::IMMUTABLE_DENAVAND_POLICIES as $lockedKey) {
            $out[$lockedKey] = 'denavand_wins';
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $map
     * @return array<string, string>
     */
    private function sanitizeStatusMapping(array $map): array
    {
        // LaserCalc may NEVER map to financial/payment/refund statuses.
        $allowedOrderStatuses = ['pending', 'processing', 'ready_to_ship', 'shipped', 'on_hold'];
        $out = [];
        foreach ($map as $lcStatus => $orderStatus) {
            $key = preg_replace('/[^a-z0-9_]/', '', strtolower(trim((string) $lcStatus))) ?? '';
            $val = strtolower(trim((string) $orderStatus));
            if ($key !== '' && in_array($val, $allowedOrderStatuses, true)) {
                $out[$key] = $val;
            }
        }
        return $out === [] ? $this->defaultStatusMapping() : $out;
    }

    /**
     * @return array<string, string>
     */
    private function defaultStatusMapping(): array
    {
        return [
            'queued' => 'pending',
            'design_review' => 'processing',
            'cutting' => 'processing',
            'engraving' => 'processing',
            'assembly' => 'processing',
            'quality_check' => 'processing',
            'ready_to_ship' => 'ready_to_ship',
            'completed' => 'ready_to_ship',
            'on_hold' => 'on_hold',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultSettings(): array
    {
        return [
            'integrationKey' => 'lasercalc',
            'isEnabled' => false,
            'apiVersion' => 'v1',
            'registrationPolicy' => 'pairing_code_only',
            'pairingCodeTtlMinutes' => 10,
            'accessTokenTtlMinutes' => 60,
            'refreshTokenTtlDays' => 30,
            'maxFileSizeMb' => 15,
            'allowedFileTypes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'dxf'],
            'logRetentionDays' => 90,
            'syncAutoEnabled' => false,
            'syncPaused' => false,
            'syncIntervalMinutes' => 15,
            'syncProductsEnabled' => true,
            'syncOrdersEnabled' => true,
            'syncCustomersEnabled' => false,
            'syncInventoryEnabled' => true,
            'syncProductionStatusEnabled' => true,
            'syncFinancialEnabled' => false,
            'syncFilesEnabled' => true,
            'conflictPolicyDefault' => 'manual_review',
            'conflictPolicies' => $this->enforceAuthoritativePolicies([]),
            'statusMapping' => $this->defaultStatusMapping(),
            'updatedAt' => null,
        ];
    }
}
