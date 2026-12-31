<?php
declare(strict_types=1);

namespace Denavand\Payment;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Server-authoritative Payment Gateway & Verification Service (PDO / MySQL / MariaDB).
 *
 * SECURITY GUARANTEES:
 *  - All SQL queries use prepared statements.
 *  - Credentials are encrypted with CredentialVault (AES-256-GCM) and NEVER returned in plaintext.
 *  - Payment amounts and order eligibility are computed exclusively on the server via $orderResolver.
 *  - Callback verification runs inside a DB transaction with SELECT ... FOR UPDATE to prevent
 *    duplicate callback processing and race conditions.
 *  - Redirect URLs returned by providers are validated against HTTPS + adapter host allowlist.
 */
final class PaymentService
{
    public function __construct(
        private PDO $pdo,
        private PaymentGatewayRegistry $registry,
        private CredentialVault $vault,
        private string $appBaseUrl
    ) {
    }

    /**
     * Returns sanitized gateway rows + extensible provider catalog for the Admin Panel.
     *
     * @return array{gateways: array<int, array<string, mixed>>, providers: array<int, array<string, mixed>>}
     */
    public function listAdminGateways(): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, provider_key, display_name, description, environment, is_enabled, is_default,
                    credentials_meta, public_settings, connection_status, last_checked_at,
                    last_error_message, sort_order, created_at, updated_at
             FROM payment_gateways
             ORDER BY is_default DESC, sort_order ASC, id ASC'
        );

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = $this->formatAdminRow($row);
        }

        return [
            'gateways' => $rows,
            'providers' => $this->registry->listMetadata(),
        ];
    }

    /**
     * Returns public-safe checkout payment options (NO credentials, NO secrets, NO internal logs).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listPublicCheckoutMethods(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, provider_key, display_name, description, environment, is_default, connection_status
             FROM payment_gateways
             WHERE is_enabled = 1
             ORDER BY is_default DESC, sort_order ASC, id ASC"
        );

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'providerKey' => (string) $row['provider_key'],
                'displayName' => (string) $row['display_name'],
                'description' => (string) ($row['description'] ?? ''),
                'isDefault' => (bool) $row['is_default'],
                'ready' => $row['connection_status'] === 'connected',
                'status' => (string) $row['connection_status'],
            ];
        }
        return $out;
    }

    /**
     * Creates a new gateway configuration with encrypted credentials.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createGateway(array $input, ?int $actorUserId, ?string $ip): array
    {
        $providerKey = trim((string) ($input['providerKey'] ?? ''));
        $adapter = $this->registry->get($providerKey);
        $meta = $adapter->getMetadata();

        $displayName = $this->sanitizeDisplayText((string) ($input['displayName'] ?? $meta['name']), 120);
        if ($displayName === '') {
            throw new InvalidArgumentException('نام نمایشی درگاه الزامی است.');
        }
        $description = $this->sanitizeDisplayText((string) ($input['description'] ?? ''), 500);
        $environment = ($input['environment'] ?? 'sandbox') === 'production' ? 'production' : 'sandbox';
        if ($environment === 'sandbox' && !$meta['supportsSandbox']) {
            $environment = 'production';
        }

        $credentials = $this->extractCredentials($input['credentials'] ?? [], $meta['credentialFields']);
        $validation = $adapter->validateCredentials($credentials, $environment);
        $connectionStatus = $validation['ok'] ? 'disconnected' : 'unconfigured';

        $isEnabled = !empty($input['isEnabled']) ? 1 : 0;
        $isDefault = !empty($input['isDefault']) ? 1 : 0;
        if ($isDefault === 1) {
            $isEnabled = 1;
        }
        $sortOrder = isset($input['sortOrder']) ? (int) $input['sortOrder'] : 0;

        $encrypted = $this->vault->encrypt($credentials);
        $credMeta = CredentialVault::buildMaskedMeta($credentials, $meta['credentialFields']);
        $publicSettings = $this->extractPublicSettings($input['publicSettings'] ?? []);

        $this->pdo->beginTransaction();
        try {
            if ($isDefault === 1) {
                $this->pdo->exec('UPDATE payment_gateways SET is_default = 0 WHERE is_default = 1');
            }

            $stmt = $this->pdo->prepare(
                'INSERT INTO payment_gateways
                    (provider_key, display_name, description, environment, is_enabled, is_default,
                     credentials_encrypted, credentials_meta, public_settings, connection_status,
                     last_error_message, sort_order, created_by, updated_by)
                 VALUES
                    (:provider_key, :display_name, :description, :environment, :is_enabled, :is_default,
                     :credentials_encrypted, :credentials_meta, :public_settings, :connection_status,
                     :last_error_message, :sort_order, :created_by, :updated_by)'
            );
            $stmt->execute([
                ':provider_key' => $providerKey,
                ':display_name' => $displayName,
                ':description' => $description !== '' ? $description : null,
                ':environment' => $environment,
                ':is_enabled' => $isEnabled,
                ':is_default' => $isDefault,
                ':credentials_encrypted' => $encrypted,
                ':credentials_meta' => json_encode($credMeta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ':public_settings' => json_encode($publicSettings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ':connection_status' => $connectionStatus,
                ':last_error_message' => $validation['ok'] ? null : implode(' ', array_values($validation['errors'])),
                ':sort_order' => $sortOrder,
                ':created_by' => $actorUserId,
                ':updated_by' => $actorUserId,
            ]);

            $newId = (int) $this->pdo->lastInsertId();
            $this->writeAuditLog($newId, $actorUserId, 'gateway_created', [
                'providerKey' => $providerKey,
                'environment' => $environment,
                'isEnabled' => (bool) $isEnabled,
                'isDefault' => (bool) $isDefault,
            ], $ip);

            $this->pdo->commit();
            return $this->getAdminGatewayById($newId);
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Updates an existing gateway. Empty credential fields preserve previously saved secrets.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateGateway(int $id, array $input, ?int $actorUserId, ?string $ip): array
    {
        $existing = $this->fetchRawGateway($id);
        if (!$existing) {
            throw new InvalidArgumentException('درگاه موردنظر یافت نشد.');
        }

        $adapter = $this->registry->get((string) $existing['provider_key']);
        $meta = $adapter->getMetadata();

        $displayName = array_key_exists('displayName', $input)
            ? $this->sanitizeDisplayText((string) $input['displayName'], 120)
            : (string) $existing['display_name'];
        if ($displayName === '') {
            throw new InvalidArgumentException('نام نمایشی درگاه نمی‌تواند خالی باشد.');
        }

        $description = array_key_exists('description', $input)
            ? $this->sanitizeDisplayText((string) $input['description'], 500)
            : (string) ($existing['description'] ?? '');

        $environment = array_key_exists('environment', $input)
            ? (($input['environment'] === 'production') ? 'production' : 'sandbox')
            : (string) $existing['environment'];
        if ($environment === 'sandbox' && !$meta['supportsSandbox']) {
            $environment = 'production';
        }

        $currentCreds = $this->vault->decrypt($existing['credentials_encrypted']);
        $incomingCreds = $this->extractCredentials($input['credentials'] ?? [], $meta['credentialFields']);
        $credentialsChanged = false;
        foreach ($incomingCreds as $k => $v) {
            if ($v !== '') {
                $currentCreds[$k] = $v;
                $credentialsChanged = true;
            }
        }

        $validation = $adapter->validateCredentials($currentCreds, $environment);
        $nextStatus = $validation['ok']
            ? ($credentialsChanged ? 'disconnected' : (string) $existing['connection_status'])
            : 'unconfigured';

        $isEnabled = array_key_exists('isEnabled', $input) ? (!empty($input['isEnabled']) ? 1 : 0) : (int) $existing['is_enabled'];
        $isDefault = array_key_exists('isDefault', $input) ? (!empty($input['isDefault']) ? 1 : 0) : (int) $existing['is_default'];
        if ($isDefault === 1) {
            $isEnabled = 1;
        }
        $sortOrder = array_key_exists('sortOrder', $input) ? (int) $input['sortOrder'] : (int) $existing['sort_order'];

        $encrypted = $this->vault->encrypt($currentCreds);
        $credMeta = CredentialVault::buildMaskedMeta($currentCreds, $meta['credentialFields']);
        $publicSettings = array_key_exists('publicSettings', $input)
            ? $this->extractPublicSettings($input['publicSettings'])
            : (json_decode((string) ($existing['public_settings'] ?? '{}'), true) ?: []);

        $this->pdo->beginTransaction();
        try {
            if ($isDefault === 1) {
                $stmtReset = $this->pdo->prepare('UPDATE payment_gateways SET is_default = 0 WHERE is_default = 1 AND id <> :id');
                $stmtReset->execute([':id' => $id]);
            }

            $stmt = $this->pdo->prepare(
                'UPDATE payment_gateways
                 SET display_name = :display_name,
                     description = :description,
                     environment = :environment,
                     is_enabled = :is_enabled,
                     is_default = :is_default,
                     credentials_encrypted = :credentials_encrypted,
                     credentials_meta = :credentials_meta,
                     public_settings = :public_settings,
                     connection_status = :connection_status,
                     last_error_message = :last_error_message,
                     sort_order = :sort_order,
                     updated_by = :updated_by
                 WHERE id = :id'
            );
            $stmt->execute([
                ':id' => $id,
                ':display_name' => $displayName,
                ':description' => $description !== '' ? $description : null,
                ':environment' => $environment,
                ':is_enabled' => $isEnabled,
                ':is_default' => $isDefault,
                ':credentials_encrypted' => $encrypted,
                ':credentials_meta' => json_encode($credMeta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ':public_settings' => json_encode($publicSettings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ':connection_status' => $nextStatus,
                ':last_error_message' => $validation['ok'] ? null : implode(' ', array_values($validation['errors'])),
                ':sort_order' => $sortOrder,
                ':updated_by' => $actorUserId,
            ]);

            $this->writeAuditLog($id, $actorUserId, 'gateway_updated', [
                'credentialsUpdated' => $credentialsChanged,
                'environment' => $environment,
                'isEnabled' => (bool) $isEnabled,
                'isDefault' => (bool) $isDefault,
            ], $ip);

            $this->pdo->commit();
            return $this->getAdminGatewayById($id);
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function deleteGateway(int $id, ?int $actorUserId, ?string $ip): void
    {
        $existing = $this->fetchRawGateway($id);
        if (!$existing) {
            throw new InvalidArgumentException('درگاه موردنظر یافت نشد.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->writeAuditLog($id, $actorUserId, 'gateway_deleted', [
                'providerKey' => $existing['provider_key'],
            ], $ip);

            $stmt = $this->pdo->prepare('DELETE FROM payment_gateways WHERE id = :id');
            $stmt->execute([':id' => $id]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Tests gateway connection via provider adapter (when supported) and records outcome.
     *
     * @return array<string, mixed>
     */
    public function testGatewayConnection(int $id, ?int $actorUserId, ?string $ip): array
    {
        $existing = $this->fetchRawGateway($id);
        if (!$existing) {
            throw new InvalidArgumentException('درگاه موردنظر یافت نشد.');
        }

        $adapter = $this->registry->get((string) $existing['provider_key']);
        $credentials = $this->vault->decrypt($existing['credentials_encrypted']);
        $result = $adapter->testConnection($credentials, (string) $existing['environment']);

        $status = in_array($result['status'], ['unconfigured', 'disconnected', 'connected', 'error'], true)
            ? $result['status']
            : 'disconnected';

        $stmt = $this->pdo->prepare(
            'UPDATE payment_gateways
             SET connection_status = :status,
                 last_checked_at = NOW(),
                 last_error_message = :err,
                 updated_by = :updated_by
             WHERE id = :id'
        );
        $stmt->execute([
            ':id' => $id,
            ':status' => $status,
            ':err' => $result['ok'] ? null : $this->sanitizeDisplayText((string) $result['message'], 500),
            ':updated_by' => $actorUserId,
        ]);

        $this->writeAuditLog($id, $actorUserId, 'gateway_connection_tested', [
            'supported' => (bool) $result['supported'],
            'ok' => (bool) $result['ok'],
            'status' => $status,
        ], $ip);

        return [
            'supported' => (bool) $result['supported'],
            'ok' => (bool) $result['ok'],
            'status' => $status,
            'message' => (string) $result['message'],
            'gateway' => $this->getAdminGatewayById($id),
        ];
    }

    /**
     * Step 2 & 3 of Checkout Flow:
     * Given a server-verified pending order (amount MUST come from DB, never browser),
     * creates an idempotent payment_transactions record and requests a payment session
     * from the active default (or chosen enabled) gateway.
     *
     * @param array{orderId: string, amountToman: int, customerMobile: string, description: string, gatewayId?: int, idempotencyKey: string} $serverOrder
     * @return array<string, mixed>
     */
    public function initiateCheckoutPayment(array $serverOrder): array
    {
        $gateway = !empty($serverOrder['gatewayId'])
            ? $this->fetchRawGateway((int) $serverOrder['gatewayId'])
            : $this->fetchDefaultEnabledGateway();

        if (!$gateway || !(bool) $gateway['is_enabled']) {
            return ['ok' => false, 'code' => 'NO_ACTIVE_GATEWAY', 'message' => 'در حال حاضر هیچ درگاه پرداخت فعالی پیکربندی نشده است.'];
        }

        $adapter = $this->registry->get((string) $gateway['provider_key']);
        $credentials = $this->vault->decrypt($gateway['credentials_encrypted']);
        $validation = $adapter->validateCredentials($credentials, (string) $gateway['environment']);
        if (!$validation['ok']) {
            return ['ok' => false, 'code' => 'GATEWAY_UNCONFIGURED', 'message' => 'تنظیمات درگاه پرداخت فعال هنوز کامل نیست.'];
        }

        $amountToman = (int) ($serverOrder['amountToman'] ?? 0);
        $amountIrr = $amountToman * 10;
        $orderId = trim((string) ($serverOrder['orderId'] ?? ''));
        // A payment attempt has its own key; the order key remains stable across retries.
        $idempotencyKey = trim((string) ($serverOrder['paymentIdempotencyKey'] ?? $serverOrder['idempotencyKey'] ?? ''));
        $providerKey = (string) $gateway['provider_key'];
        if ($amountToman < 1 || $orderId === '' || !preg_match('/^[A-Za-z0-9._:-]{16,128}$/', $idempotencyKey)) {
            throw new InvalidArgumentException('شناسه سفارش، مبلغ یا کلید یکتای تلاش پرداخت معتبر نیست.');
        }

        $statusToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $callbackUrl = rtrim($this->appBaseUrl, '/') . '/api/payment/callback/' . rawurlencode($providerKey);

        // Serialize all payment attempts for one order, including attempts with different keys.
        // The lock is released before network I/O; an initiated DB row then blocks duplicate charges.
        $lockName = 'dnv_pay_' . substr(hash('sha256', $orderId), 0, 48);
        $lockStmt = $this->pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lockStmt->execute([$lockName]);
        if ((int) $lockStmt->fetchColumn() !== 1) {
            throw new RuntimeException('درخواست پرداخت دیگری برای این سفارش در حال پردازش است؛ کمی بعد دوباره تلاش کنید.', 409);
        }

        $transactionId = 0;
        try {
            $this->pdo->beginTransaction();
            try {
                $orderStmt = $this->pdo->prepare('SELECT total_toman,status,payment_status,payment_gateway_id FROM orders WHERE id=? LIMIT 1');
                $orderStmt->execute([$orderId]);
                $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
                if (!$order) throw new InvalidArgumentException('سفارش موردنظر برای پرداخت یافت نشد.');
                if ((int) $order['total_toman'] !== $amountToman || (int) $order['payment_gateway_id'] !== (int) $gateway['id']) {
                    throw new RuntimeException('مبلغ یا درگاه پرداخت با سفارش ثبت‌شده مطابقت ندارد.', 409);
                }
                if ($order['payment_status'] === 'paid' || $order['status'] !== 'pending_payment' || $order['payment_status'] !== 'pending') {
                    $this->pdo->commit();
                    return ['ok' => false, 'code' => $order['payment_status'] === 'paid' ? 'ORDER_ALREADY_PAID' : 'ORDER_NOT_PAYABLE', 'orderId' => $orderId, 'message' => 'این سفارش در وضعیت قابل پرداخت آنلاین نیست.'];
                }

                $existingStmt = $this->pdo->prepare('SELECT * FROM payment_transactions WHERE idempotency_key=? LIMIT 1');
                $existingStmt->execute([$idempotencyKey]);
                $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
                if ($existing) {
                    if ((string) $existing['order_id'] !== $orderId || (int) $existing['amount_toman'] !== $amountToman || (int) $existing['gateway_id'] !== (int) $gateway['id']) {
                        throw new RuntimeException('کلید تکرارپذیری قبلاً برای سفارش یا مبلغ دیگری استفاده شده است.', 409);
                    }
                    if ($existing['status'] === 'redirected' && $providerKey === 'zibal' && preg_match('/^[1-9][0-9]{0,19}$/', (string) $existing['authority'])) {
                        $replayToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                        $renew = $this->pdo->prepare('UPDATE payment_transactions SET status_token_hash=?,status_token_expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE id=?');
                        $renew->execute([hash('sha256', $replayToken), (int) $existing['id']]);
                        $this->pdo->commit();
                        return ['ok' => true, 'orderId' => $orderId, 'transactionId' => (int) $existing['id'], 'providerKey' => $providerKey, 'redirectUrl' => 'https://gateway.zibal.ir/start/' . rawurlencode((string) $existing['authority']), 'statusToken' => $replayToken];
                    }
                    if (in_array($existing['status'], ['initiated', 'verifying'], true)) {
                        $pendingToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                        $renew = $this->pdo->prepare('UPDATE payment_transactions SET status_token_hash=?,status_token_expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE id=?');
                        $renew->execute([hash('sha256', $pendingToken), (int) $existing['id']]);
                        $this->pdo->commit();
                        return ['ok' => false, 'pending' => true, 'status' => 'pending', 'statusToken' => $pendingToken, 'orderId' => $orderId, 'transactionId' => (int) $existing['id'], 'message' => 'نتیجه درخواست قبلی هنوز قطعی نیست؛ پرداخت جدیدی ایجاد نکنید.'];
                    }
                    $this->pdo->commit();
                    return ['ok' => false, 'code' => $existing['status'] === 'paid' ? 'ORDER_ALREADY_PAID' : 'PAYMENT_ATTEMPT_EXISTS', 'orderId' => $orderId, 'transactionId' => (int) $existing['id'], 'message' => 'برای این کلید تلاش پرداخت قبلاً ثبت شده است.'];
                }

                // Any active transaction blocks a second charge, even when the retry has a new key.
                $activeStmt = $this->pdo->prepare("SELECT * FROM payment_transactions WHERE order_id=? AND status IN ('initiated','redirected','verifying','paid','amount_mismatch') ORDER BY id DESC LIMIT 1");
                $activeStmt->execute([$orderId]);
                $active = $activeStmt->fetch(PDO::FETCH_ASSOC);
                if ($active) {
                    if ((int) $active['gateway_id'] !== (int) $gateway['id']) {
                        $this->pdo->commit();
                        return ['ok' => false, 'code' => 'ACTIVE_PAYMENT_GATEWAY_MISMATCH', 'message' => 'برای این سفارش یک تلاش پرداخت فعال با درگاه دیگری وجود دارد.'];
                    }
                    if ($active['status'] === 'redirected' && $providerKey === 'zibal' && preg_match('/^[1-9][0-9]{0,19}$/', (string) $active['authority'])) {
                        $resumeToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                        $renew = $this->pdo->prepare('UPDATE payment_transactions SET status_token_hash=?,status_token_expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE id=?');
                        $renew->execute([hash('sha256', $resumeToken), (int) $active['id']]);
                        $this->pdo->commit();
                        return ['ok' => true, 'orderId' => $orderId, 'transactionId' => (int) $active['id'], 'providerKey' => $providerKey, 'redirectUrl' => 'https://gateway.zibal.ir/start/' . rawurlencode((string) $active['authority']), 'statusToken' => $resumeToken];
                    }
                    if (in_array($active['status'], ['initiated', 'verifying'], true)) {
                        $pendingToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                        $renew = $this->pdo->prepare('UPDATE payment_transactions SET status_token_hash=?,status_token_expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE id=?');
                        $renew->execute([hash('sha256', $pendingToken), (int) $active['id']]);
                        $this->pdo->commit();
                        return ['ok' => false, 'pending' => true, 'status' => 'pending', 'statusToken' => $pendingToken, 'orderId' => $orderId, 'transactionId' => (int) $active['id'], 'message' => 'نتیجه درخواست قبلی هنوز قطعی نیست؛ پرداخت جدیدی ایجاد نکنید.'];
                    }
                    $this->pdo->commit();
                    $code = $active['status'] === 'paid' ? 'ORDER_ALREADY_PAID' : ($active['status'] === 'amount_mismatch' ? 'PAYMENT_AMOUNT_MISMATCH' : 'PAYMENT_ATTEMPT_IN_PROGRESS');
                    return ['ok' => false, 'code' => $code, 'orderId' => $orderId, 'transactionId' => (int) $active['id'], 'message' => $active['status'] === 'paid' ? 'این سفارش قبلاً پرداخت شده است.' : 'این سفارش یک تراکنش نیازمند بررسی دارد؛ از ایجاد پرداخت تکراری خودداری شد.'];
                }

                $stmt = $this->pdo->prepare(
                    'INSERT INTO payment_transactions
                        (order_id,gateway_id,provider_key,idempotency_key,status_token_hash,status_token_expires_at,amount_toman,amount_irr,currency,status)
                     VALUES
                        (:order_id,:gateway_id,:provider_key,:idempotency_key,:status_token_hash,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY),:amount_toman,:amount_irr,"IRR","initiated")'
                );
                $stmt->execute([
                    ':order_id' => $orderId,
                    ':gateway_id' => (int) $gateway['id'],
                    ':provider_key' => $providerKey,
                    ':idempotency_key' => $idempotencyKey,
                    ':status_token_hash' => hash('sha256', $statusToken),
                    ':amount_toman' => $amountToman,
                    ':amount_irr' => $amountIrr,
                ]);
                $transactionId = (int) $this->pdo->lastInsertId();
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }

        $initRes = $adapter->initiatePayment([
            'orderId' => $orderId,
            'transactionId' => $transactionId,
            'amountToman' => $amountToman,
            'amountIrr' => $amountIrr,
            'callbackUrl' => $callbackUrl,
            'mobile' => (string) ($serverOrder['customerMobile'] ?? ''),
            'description' => (string) ($serverOrder['description'] ?? "Order {$orderId}"),
            'idempotencyKey' => $idempotencyKey,
        ], $credentials, (string) $gateway['environment']);

        if (empty($initRes['ok']) || empty($initRes['redirectUrl'])) {
            $uncertain = !empty($initRes['uncertain']);
            $failStmt = $this->pdo->prepare('UPDATE payment_transactions SET status=:status,gateway_status_code=:code WHERE id=:id');
            $failStmt->execute([
                ':id' => $transactionId,
                ':status' => $uncertain ? 'initiated' : 'failed',
                ':code' => (string) ($initRes['gatewayStatusCode'] ?? 'INIT_FAILED'),
            ]);
            return [
                'ok' => false,
                'pending' => $uncertain,
                'status' => $uncertain ? 'pending' : 'failed',
                'statusToken' => $uncertain ? $statusToken : null,
                'code' => (string) ($initRes['gatewayStatusCode'] ?? 'INIT_FAILED'),
                'orderId' => $orderId,
                'transactionId' => $transactionId,
                'message' => (string) ($initRes['errorMessage'] ?? 'ایجاد نشست پرداخت در درگاه ناموفق بود.'),
            ];
        }

        $redirectUrl = (string) $initRes['redirectUrl'];
        $allowedHosts = $adapter->getMetadata()['allowedRedirectHosts'] ?? [];
        if (!$this->isAllowedRedirectUrl($redirectUrl, $allowedHosts)) {
            throw new RuntimeException('Redirect URL returned by payment adapter is not allowed.');
        }

        $updStmt = $this->pdo->prepare(
            'UPDATE payment_transactions
             SET status="redirected",authority=:authority,gateway_status_code=:code
             WHERE id=:id'
        );
        $updStmt->execute([
            ':id' => $transactionId,
            ':authority' => isset($initRes['authority']) ? (string) $initRes['authority'] : null,
            ':code' => (string) ($initRes['gatewayStatusCode'] ?? 'OK'),
        ]);
        $health = $this->pdo->prepare("UPDATE payment_gateways SET connection_status='connected',last_checked_at=UTC_TIMESTAMP(),last_error_message=NULL WHERE id=?");
        $health->execute([(int) $gateway['id']]);

        return [
            'ok' => true,
            'orderId' => $orderId,
            'transactionId' => $transactionId,
            'providerKey' => $providerKey,
            'redirectUrl' => $redirectUrl,
            'statusToken' => $statusToken,
        ];
    }

    /**
     * Step 6 & 7 of Checkout Flow:
     * Independently verifies returning payment server-to-server inside a locked DB transaction.
     * Prevents duplicate processing, repeated callbacks, and amount/order tampering.
     *
     * @param array<string, mixed> $callbackParams
     * @param callable(string, array<string, mixed>): void $markOrderPaidCallback
     * @return array<string, mixed>
     */
    public function verifyCallback(
        string $providerKey,
        string $authority,
        array $callbackParams,
        callable $markOrderPaidCallback
    ): array {
        $adapter = $this->registry->get($providerKey);

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM payment_transactions
                 WHERE provider_key = :provider_key AND authority = :authority
                 LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([
                ':provider_key' => $providerKey,
                ':authority' => $authority,
            ]);
            $tx = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$tx) {
                $this->pdo->commit();
                return ['verified' => false, 'status' => 'not_found', 'orderId' => '', 'transactionId' => 0];
            }

            // Idempotency guard: if already paid, DO NOT process again
            if ($tx['status'] === 'paid') {
                $dupStmt = $this->pdo->prepare(
                    'UPDATE payment_transactions SET callback_count = callback_count + 1 WHERE id = :id'
                );
                $dupStmt->execute([':id' => (int) $tx['id']]);
                $this->pdo->commit();

                return [
                    'verified' => true,
                    'duplicate' => true,
                    'status' => 'paid',
                    'orderId' => (string) $tx['order_id'],
                    'transactionId' => (int) $tx['id'],
                    'referenceId' => (string) ($tx['reference_id'] ?? ''),
                ];
            }

            // Only allow verification from expected pending states
            if (!in_array($tx['status'], ['initiated', 'redirected', 'verifying'], true)) {
                $this->pdo->commit();
                return [
                    'verified' => false,
                    'status' => (string) $tx['status'],
                    'orderId' => (string) $tx['order_id'],
                    'transactionId' => (int) $tx['id'],
                ];
            }

            $gateway = $this->fetchRawGateway((int) $tx['gateway_id']);
            if (!$gateway) {
                $this->pdo->rollBack();
                throw new RuntimeException('Associated payment gateway configuration is missing.');
            }

            $credentials = $this->vault->decrypt($gateway['credentials_encrypted']);

            $markVerifying = $this->pdo->prepare(
                'UPDATE payment_transactions
                 SET status = "verifying", callback_count = callback_count + 1
                 WHERE id = :id'
            );
            $markVerifying->execute([':id' => (int) $tx['id']]);

            // Server-to-server verification call with PSP
            $verifyRes = $adapter->verifyCallback($tx, $callbackParams, $credentials, (string) $gateway['environment']);

            if (empty($verifyRes['verified'])) {
                $failStatus = in_array(($verifyRes['status'] ?? ''), ['cancelled', 'failed', 'amount_mismatch', 'verifying'], true)
                    ? $verifyRes['status']
                    : 'failed';
                $failStmt = $this->pdo->prepare(
                    'UPDATE payment_transactions
                     SET status = :status,
                         gateway_status_code = :code,
                         verify_meta = :meta
                     WHERE id = :id'
                );
                $failStmt->execute([
                    ':id' => (int) $tx['id'],
                    ':status' => $failStatus,
                    ':code' => (string) ($verifyRes['gatewayStatusCode'] ?? 'VERIFY_FAILED'),
                    ':meta' => json_encode($verifyRes['sanitizedMeta'] ?? [], JSON_UNESCAPED_UNICODE),
                ]);
                $this->pdo->commit();

                return [
                    'verified' => false,
                    'status' => $failStatus,
                    'orderId' => (string) $tx['order_id'],
                    'transactionId' => (int) $tx['id'],
                    'errorMessage' => (string) ($verifyRes['errorMessage'] ?? 'تأیید پرداخت ناموفق بود.'),
                ];
            }

            // Strict amount validation (must match stored server amount in IRR exactly)
            $expectedIrr = (int) $tx['amount_irr'];
            $verifiedIrr = (int) ($verifyRes['verifiedAmountIrr'] ?? -1);
            if ($verifiedIrr !== $expectedIrr) {
                $mismatchStmt = $this->pdo->prepare(
                    'UPDATE payment_transactions
                     SET status = "amount_mismatch", gateway_status_code = "AMOUNT_MISMATCH"
                     WHERE id = :id'
                );
                $mismatchStmt->execute([':id' => (int) $tx['id']]);
                $this->pdo->commit();

                return [
                    'verified' => false,
                    'status' => 'amount_mismatch',
                    'orderId' => (string) $tx['order_id'],
                    'transactionId' => (int) $tx['id'],
                    'errorMessage' => 'مبلغ تأییدشده توسط درگاه با مبلغ سفارش مطابقت ندارد.',
                ];
            }

            $refId = trim((string) ($verifyRes['referenceId'] ?? ''));
            if ($refId === '') {
                $this->pdo->rollBack();
                throw new RuntimeException('Provider verification succeeded without a reference ID.');
            }

            $paidStmt = $this->pdo->prepare(
                'UPDATE payment_transactions
                 SET status = "paid",
                     reference_id = :ref,
                     card_pan_masked = :pan,
                     gateway_status_code = :code,
                     verify_meta = :meta,
                     verified_at = NOW()
                 WHERE id = :id'
            );
            $paidStmt->execute([
                ':id' => (int) $tx['id'],
                ':ref' => $refId,
                ':pan' => isset($verifyRes['cardPanMasked']) ? substr((string) $verifyRes['cardPanMasked'], 0, 32) : null,
                ':code' => (string) ($verifyRes['gatewayStatusCode'] ?? 'PAID'),
                ':meta' => json_encode($verifyRes['sanitizedMeta'] ?? [], JSON_UNESCAPED_UNICODE),
            ]);

            // Domain hook: update existing `orders` table atomically inside same transaction
            $markOrderPaidCallback((string) $tx['order_id'], [
                'gatewayId' => (int) $tx['gateway_id'],
                'transactionId' => (int) $tx['id'],
                'referenceId' => $refId,
                'amountIrr' => $expectedIrr,
            ]);

            $this->pdo->commit();

            return [
                'verified' => true,
                'status' => 'paid',
                'orderId' => (string) $tx['order_id'],
                'transactionId' => (int) $tx['id'],
                'referenceId' => $refId,
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function getPublicPaymentStatus(string $orderId,int $transactionId,string $statusToken): array
    {
        if($transactionId<1||strlen($statusToken)<40||strlen($statusToken)>128)throw new InvalidArgumentException('شناسه استعلام پرداخت معتبر نیست.');
        $q=$this->pdo->prepare('SELECT t.status,t.reference_id,t.amount_toman,t.verified_at,t.status_token_hash,t.status_token_expires_at,o.payment_status FROM payment_transactions t JOIN orders o ON o.id=t.order_id WHERE t.id=? AND t.order_id=? LIMIT 1');
        $q->execute([$transactionId,$orderId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||empty($row['status_token_hash'])||!hash_equals((string)$row['status_token_hash'],hash('sha256',$statusToken))||empty($row['status_token_expires_at'])||strtotime((string)$row['status_token_expires_at'].' UTC')<time())throw new InvalidArgumentException('مجوز استعلام وضعیت پرداخت معتبر نیست.');
        $paid=$row['status']==='paid'&&$row['payment_status']==='paid';
        $publicStatus=in_array((string)$row['status'],['initiated','redirected','verifying'],true)?'pending':(string)$row['status'];
        return ['verifiedByServer'=>$paid,'status'=>$paid?'paid':$publicStatus,'orderId'=>$orderId,'referenceId'=>$paid?(string)($row['reference_id']??''):'','amountToman'=>(int)$row['amount_toman'],'paidAt'=>$paid?$row['verified_at']:null];
    }

    /**
     * @return array<string, mixed>
     */
    private function getAdminGatewayById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, provider_key, display_name, description, environment, is_enabled, is_default,
                    credentials_meta, public_settings, connection_status, last_checked_at,
                    last_error_message, sort_order, created_at, updated_at
             FROM payment_gateways
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Gateway record not found after mutation.');
        }
        return $this->formatAdminRow($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchRawGateway(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM payment_gateways WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchDefaultEnabledGateway(): ?array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM payment_gateways
             WHERE is_enabled = 1
             ORDER BY is_default DESC, sort_order ASC, id ASC
             LIMIT 1'
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatAdminRow(array $row): array
    {
        $providerKey = (string) $row['provider_key'];
        $meta = $this->registry->has($providerKey)
            ? $this->registry->get($providerKey)->getMetadata()
            : ['key' => $providerKey, 'name' => $providerKey, 'supportsSandbox' => false, 'supportsConnectionTest' => false];

        return [
            'id' => (int) $row['id'],
            'providerKey' => $providerKey,
            'providerName' => (string) ($meta['name'] ?? $providerKey),
            'supportsSandbox' => (bool) ($meta['supportsSandbox'] ?? false),
            'supportsConnectionTest' => (bool) ($meta['supportsConnectionTest'] ?? false),
            'displayName' => (string) $row['display_name'],
            'description' => (string) ($row['description'] ?? ''),
            'environment' => (string) $row['environment'],
            'isEnabled' => (bool) $row['is_enabled'],
            'isDefault' => (bool) $row['is_default'],
            // Masked indicators ONLY — zero plaintext secrets ever leave the server
            'credentialsMeta' => json_decode((string) ($row['credentials_meta'] ?? '{}'), true) ?: new \stdClass(),
            'publicSettings' => json_decode((string) ($row['public_settings'] ?? '{}'), true) ?: new \stdClass(),
            'connectionStatus' => (string) $row['connection_status'],
            'lastCheckedAt' => $row['last_checked_at'],
            'lastErrorMessage' => $row['last_error_message'],
            'sortOrder' => (int) $row['sort_order'],
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
        ];
    }

    /**
     * @param mixed $raw
     * @param array<int, array{name: string}> $schema
     * @return array<string, string>
     */
    private function extractCredentials(mixed $raw, array $schema): array
    {
        $allowed = array_column($schema, 'name');
        $clean = [];
        if (!is_array($raw)) {
            return $clean;
        }
        foreach ($allowed as $key) {
            if (array_key_exists($key, $raw) && is_scalar($raw[$key])) {
                $clean[$key] = trim((string) $raw[$key]);
            }
        }
        return $clean;
    }

    /**
     * @param mixed $raw
     * @return array<string, scalar>
     */
    private function extractPublicSettings(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $allowedKeys = ['note', 'checkoutLabel'];
        $clean = [];
        foreach ($allowedKeys as $key) {
            if (isset($raw[$key]) && is_scalar($raw[$key])) {
                $clean[$key] = $this->sanitizeDisplayText((string) $raw[$key], 240);
            }
        }
        return $clean;
    }

    /**
     * @param array<int, string> $allowedHosts
     */
    private function isAllowedRedirectUrl(string $url, array $allowedHosts): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '') {
            return false;
        }
        return in_array($host, array_map('strtolower', $allowedHosts), true);
    }

    private function sanitizeDisplayText(string $raw, int $maxLen): string
    {
        $trimmed = trim(strip_tags($raw));
        return mb_substr($trimmed, 0, $maxLen, 'UTF-8');
    }

    /**
     * @param array<string, mixed> $details
     */
    private function writeAuditLog(?int $gatewayId, ?int $actorUserId, string $action, array $details, ?string $ip): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO payment_audit_logs (gateway_id, actor_user_id, action, details, ip_address)
             VALUES (:gateway_id, :actor_user_id, :action, :details, :ip_address)'
        );
        $stmt->execute([
            ':gateway_id' => $gatewayId,
            ':actor_user_id' => $actorUserId,
            ':action' => $action,
            ':details' => json_encode($details, JSON_UNESCAPED_UNICODE),
            ':ip_address' => $ip ? substr($ip, 0, 45) : null,
        ]);
    }
}
