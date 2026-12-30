<?php
declare(strict_types=1);

namespace Denavand\LaserCalc;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Device pairing, bearer authentication, single-use rotating refresh tokens,
 * replay nonce checking, and instant device revocation.
 */
final class DeviceAuthService
{
    private const MAX_CLOCK_SKEW_SECONDS = 300;
    private const ACTIVE_WINDOW_MINUTES = 10;

    public function __construct(
        private PDO $pdo,
        private SecurityHelper $security,
        private SettingsRepository $settings,
        private AuditLogger $audit,
        private RateLimiter $rateLimiter
    ) {
    }

    /**
     * Generates a temporary, single-use pairing code (returned ONCE to admin, stored hashed).
     *
     * @return array{id: int, pairingCode: string, codeHint: string, intendedDeviceName: string, expiresAt: string, ttlMinutes: int}
     */
    public function createPairingCode(string $intendedDeviceName, int $actorUserId, ?string $ip): array
    {
        $cfg = $this->settings->getSettings();
        if (!$cfg['isEnabled']) {
            throw new InvalidArgumentException('ابتدا اتصال LaserCalc را در بخش پیکربندی فعال کنید.');
        }
        if ($cfg['registrationPolicy'] !== 'pairing_code_only') {
            throw new InvalidArgumentException('ثبت دستگاه جدید در تنظیمات فعلی غیرفعال است.');
        }

        $cleanName = SecurityHelper::safeTruncate($intendedDeviceName, 120);
        if ($cleanName === '') {
            throw new InvalidArgumentException('نام دستگاه مقصد الزامی است.');
        }

        $plainCode = SecurityHelper::generatePairingCode();
        $codeHash = $this->security->hashSecret($plainCode);
        $codeHint = substr($plainCode, 0, 6) . '••••';
        $ttl = max(2, min(30, (int) $cfg['pairingCodeTtlMinutes']));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + ($ttl * 60));

        $stmt = $this->pdo->prepare(
            "INSERT INTO integration_pairing_codes
             (integration_key, code_hash, code_hint, intended_device_name, created_by_user_id, expires_at)
             VALUES ('lasercalc', :code_hash, :code_hint, :device_name, :created_by, :expires_at)"
        );
        $stmt->execute([
            ':code_hash' => $codeHash,
            ':code_hint' => $codeHint,
            ':device_name' => $cleanName,
            ':created_by' => $actorUserId,
            ':expires_at' => $expiresAt,
        ]);

        $id = (int) $this->pdo->lastInsertId();

        $this->audit->logAudit(
            'pairing_code.created',
            'کد جفت‌سازی موقت برای دستگاه جدید ایجاد شد.',
            'info',
            'success',
            'admin',
            $actorUserId,
            null,
            'pairing_code',
            (string) $id,
            $ip,
            null,
            ['codeHint' => $codeHint, 'intendedDeviceName' => $cleanName, 'ttlMinutes' => $ttl]
        );

        return [
            'id' => $id,
            'pairingCode' => $plainCode,
            'codeHint' => $codeHint,
            'intendedDeviceName' => $cleanName,
            'expiresAt' => $expiresAt . 'Z',
            'ttlMinutes' => $ttl,
        ];
    }

    /**
     * Exchanges a short-lived pairing code for an independent device identity + rotating tokens.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function pairDevice(array $payload, ?string $ip, ?string $userAgent): array
    {
        $this->rateLimiter->enforce('lasercalc_pair_ip', $ip ?? 'unknown', 10, 900);
        $this->rateLimiter->enforce('lasercalc_pair_global', 'global', 60, 900);

        $cfg = $this->settings->getSettings();
        if (!$cfg['isEnabled'] || $cfg['registrationPolicy'] !== 'pairing_code_only') {
            $this->audit->logAudit('device.pair_blocked', 'تلاش جفت‌سازی در زمان غیرفعال بودن اتصال مسدود شد.', 'security', 'blocked', 'anonymous', null, null, null, null, $ip, $userAgent);
            throw new RuntimeException('سرویس جفت‌سازی دستگاه در حال حاضر غیرفعال است.', 403);
        }

        $rawCode = (string) ($payload['pairingCode'] ?? '');
        $normalizedCode = SecurityHelper::normalizePairingCode($rawCode);
        if (strlen($normalizedCode) < 10) {
            throw new InvalidArgumentException('کد جفت‌سازی نامعتبر است.');
        }

        $codeHash = $this->security->hashSecret($normalizedCode);

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM integration_pairing_codes
                 WHERE code_hash = :code_hash
                 LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([':code_hash' => $codeHash]);
            $codeRow = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$codeRow) {
                $this->pdo->rollBack();
                $this->audit->logAudit('device.pair_failed', 'تلاش جفت‌سازی با کد نامعتبر.', 'security', 'failure', 'anonymous', null, null, null, null, $ip, $userAgent);
                throw new RuntimeException('کد جفت‌سازی معتبر نیست یا منقضی شده است.', 401);
            }

            if ($codeRow['used_at'] !== null || $codeRow['revoked_at'] !== null || strtotime((string) $codeRow['expires_at'] . ' UTC') < time()) {
                $this->pdo->rollBack();
                $this->audit->logAudit('device.pair_failed', 'تلاش استفاده مجدد یا منقضی از کد جفت‌سازی.', 'security', 'blocked', 'anonymous', null, null, 'pairing_code', (string) $codeRow['id'], $ip, $userAgent);
                throw new RuntimeException('کد جفت‌سازی معتبر نیست یا منقضی شده است.', 401);
            }

            $deviceUid = SecurityHelper::generateUid('lcdev');
            $deviceName = SecurityHelper::safeTruncate((string) ($payload['deviceName'] ?? $codeRow['intended_device_name']), 120);
            if ($deviceName === '') {
                $deviceName = (string) $codeRow['intended_device_name'];
            }
            $hostname = isset($payload['hostname']) ? SecurityHelper::safeTruncate((string) $payload['hostname'], 120) : null;
            $osInfo = isset($payload['osInfo']) ? SecurityHelper::safeTruncate((string) $payload['osInfo'], 120) : null;
            $appVersion = isset($payload['appVersion']) ? SecurityHelper::safeTruncate((string) $payload['appVersion'], 40) : null;

            $insertDev = $this->pdo->prepare(
                "INSERT INTO integration_devices
                 (device_uid, integration_key, device_name, hostname, os_info, app_version, status, health_status, last_ip, last_seen_at, paired_by_user_id)
                 VALUES (:uid, 'lasercalc', :name, :hostname, :os_info, :app_version, 'active', 'healthy', :ip, UTC_TIMESTAMP(), :paired_by)"
            );
            $insertDev->execute([
                ':uid' => $deviceUid,
                ':name' => $deviceName,
                ':hostname' => $hostname,
                ':os_info' => $osInfo,
                ':app_version' => $appVersion,
                ':ip' => SecurityHelper::normalizeIp($ip),
                ':paired_by' => (int) $codeRow['created_by_user_id'],
            ]);
            $deviceId = (int) $this->pdo->lastInsertId();

            // Invalidate pairing code atomically so it can NEVER be reused.
            $markUsed = $this->pdo->prepare(
                'UPDATE integration_pairing_codes
                 SET used_at = UTC_TIMESTAMP(), used_by_device_id = :device_id
                 WHERE id = :id'
            );
            $markUsed->execute([':device_id' => $deviceId, ':id' => (int) $codeRow['id']]);

            $tokenFamily = bin2hex(random_bytes(16));
            $bundle = $this->issueTokenPair($deviceId, $tokenFamily, $cfg);

            $this->pdo->commit();

            $this->audit->logAudit(
                'device.paired',
                'دستگاه LaserCalc با موفقیت جفت‌سازی و ثبت شد.',
                'info',
                'success',
                'device',
                null,
                $deviceId,
                'device',
                $deviceUid,
                $ip,
                $userAgent,
                ['deviceName' => $deviceName, 'appVersion' => $appVersion]
            );

            return [
                'device' => [
                    'id' => $deviceId,
                    'deviceUid' => $deviceUid,
                    'deviceName' => $deviceName,
                    'appVersion' => $appVersion,
                    'status' => 'active',
                ],
                'auth' => $bundle,
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Authenticates a device request via Authorization: Bearer <token>.
     * Optionally verifies replay-protection headers (`X-Denavand-Timestamp` + `X-Denavand-Nonce`).
     *
     * @return array{id: int, deviceUid: string, deviceName: string, tokenId: int, tokenFamily: string}
     */
    public function authenticateDevice(
        ?string $authHeader,
        ?string $ip,
        ?string $userAgent,
        ?string $timestampHeader = null,
        ?string $nonceHeader = null,
        bool $requireReplayHeaders = false
    ): array {
        $this->rateLimiter->enforce('lasercalc_api_ip', $ip ?? 'unknown', 180, 60);

        $cfg = $this->settings->getSettings();
        if (!$cfg['isEnabled']) {
            throw new RuntimeException('اتصال LaserCalc غیرفعال است.', 503);
        }

        $plainToken = SecurityHelper::extractBearerToken($authHeader);
        if ($plainToken === null) {
            $this->audit->logAudit('auth.missing_token', 'درخواست API دستگاه بدون توکن معتبر.', 'security', 'failure', 'anonymous', null, null, null, null, $ip, $userAgent);
            throw new RuntimeException('احراز هویت دستگاه انجام نشد.', 401);
        }

        $tokenHash = $this->security->hashSecret($plainToken);
        $stmt = $this->pdo->prepare(
            "SELECT t.id AS token_id, t.device_id, t.token_family, t.expires_at, t.revoked_at,
                    d.device_uid, d.device_name, d.status AS device_status
             FROM integration_api_tokens t
             INNER JOIN integration_devices d ON d.id = t.device_id
             WHERE t.token_hash = :hash AND t.token_type = 'access'
             LIMIT 1"
        );
        $stmt->execute([':hash' => $tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || $row['revoked_at'] !== null || strtotime((string) $row['expires_at'] . ' UTC') < time()) {
            $this->audit->logAudit('auth.invalid_token', 'توکن دسترسی دستگاه نامعتبر، منقضی یا لغو شده است.', 'security', 'failure', 'anonymous', null, null, null, null, $ip, $userAgent);
            throw new RuntimeException('توکن دسترسی نامعتبر یا منقضی شده است.', 401);
        }

        if ($row['device_status'] !== 'active') {
            $this->audit->logAudit('auth.device_blocked', 'تلاش دسترسی از دستگاه غیرفعال یا لغوشده.', 'security', 'blocked', 'device', null, (int) $row['device_id'], 'device', (string) $row['device_uid'], $ip, $userAgent);
            throw new RuntimeException('دسترسی این دستگاه غیرفعال یا لغو شده است.', 403);
        }

        $deviceId = (int) $row['device_id'];

        if ($requireReplayHeaders || ($timestampHeader !== null && $nonceHeader !== null)) {
            $this->verifyReplayHeaders($deviceId, $timestampHeader, $nonceHeader);
        }

        $this->pdo->prepare('UPDATE integration_api_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = :id')
            ->execute([':id' => (int) $row['token_id']]);
        $this->pdo->prepare("UPDATE integration_devices SET last_seen_at = UTC_TIMESTAMP(), last_ip = :ip WHERE id = :id")
            ->execute([':ip' => SecurityHelper::normalizeIp($ip), ':id' => $deviceId]);

        return [
            'id' => $deviceId,
            'deviceUid' => (string) $row['device_uid'],
            'deviceName' => (string) $row['device_name'],
            'tokenId' => (int) $row['token_id'],
            'tokenFamily' => (string) $row['token_family'],
        ];
    }

    /**
     * Rotates a single-use refresh token. Detects token reuse and revokes the entire token family.
     *
     * @return array<string, mixed>
     */
    public function refreshToken(string $plainRefreshToken, ?string $ip, ?string $userAgent): array
    {
        $this->rateLimiter->enforce('lasercalc_refresh_ip', $ip ?? 'unknown', 30, 300);

        $clean = trim($plainRefreshToken);
        if (strlen($clean) < 20) {
            throw new RuntimeException('توکن بازیابی نامعتبر است.', 401);
        }

        $cfg = $this->settings->getSettings();
        $hash = $this->security->hashSecret($clean);

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                "SELECT t.*, d.status AS device_status, d.device_uid
                 FROM integration_api_tokens t
                 INNER JOIN integration_devices d ON d.id = t.device_id
                 WHERE t.token_hash = :hash AND t.token_type = 'refresh'
                 LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([':hash' => $hash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                $this->pdo->rollBack();
                throw new RuntimeException('توکن بازیابی نامعتبر است.', 401);
            }

            $deviceId = (int) $row['device_id'];
            $family = (string) $row['token_family'];

            // Reuse detection: if a rotated refresh token is presented again, revoke the entire family!
            if ($row['rotated_at'] !== null || $row['revoked_at'] !== null) {
                $this->revokeTokenFamily($family, 'refresh_reuse_detected');
                $this->pdo->commit();
                $this->audit->logAudit('auth.refresh_reuse_detected', 'تلاش استفاده مجدد از توکن بازیابی؛ کل خانواده توکن لغو شد.', 'security', 'blocked', 'device', null, $deviceId, 'device', (string) $row['device_uid'], $ip, $userAgent);
                throw new RuntimeException('امنیت نشست به خطر افتاده و توکن‌ها لغو شدند. دستگاه باید دوباره جفت‌سازی شود.', 401);
            }

            if (strtotime((string) $row['expires_at'] . ' UTC') < time() || $row['device_status'] !== 'active' || !$cfg['isEnabled']) {
                $this->pdo->rollBack();
                throw new RuntimeException('توکن بازیابی منقضی یا غیرمجاز است.', 401);
            }

            $this->pdo->prepare('UPDATE integration_api_tokens SET rotated_at = UTC_TIMESTAMP(), last_used_at = UTC_TIMESTAMP() WHERE id = :id')
                ->execute([':id' => (int) $row['id']]);

            $bundle = $this->issueTokenPair($deviceId, $family, $cfg);
            $this->pdo->commit();

            $this->audit->logAudit('auth.token_rotated', 'توکن دسترسی دستگاه با موفقیت تمدید و چرخش داده شد.', 'info', 'success', 'device', null, $deviceId, 'device', (string) $row['device_uid'], $ip, $userAgent);

            return $bundle;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function disconnectDevice(int $deviceId, string $tokenFamily, ?string $ip): void
    {
        $this->revokeTokenFamily($tokenFamily, 'device_disconnect');
        $this->audit->logAudit('device.disconnected', 'دستگاه LaserCalc از نشست فعلی خارج شد.', 'info', 'success', 'device', null, $deviceId, 'device', (string) $deviceId, $ip);
    }

    public function setDeviceStatus(int $deviceId, string $status, int $actorUserId, ?string $ip, ?string $reason = null): void
    {
        if (!in_array($status, ['active', 'disabled', 'revoked'], true)) {
            throw new InvalidArgumentException('وضعیت دستگاه نامعتبر است.');
        }

        $exists = $this->pdo->prepare('SELECT device_uid, device_name FROM integration_devices WHERE id = :id LIMIT 1');
        $exists->execute([':id' => $deviceId]);
        $dev = $exists->fetch(PDO::FETCH_ASSOC);
        if (!$dev) {
            throw new InvalidArgumentException('دستگاه مورد نظر یافت نشد.');
        }

        $this->pdo->beginTransaction();
        try {
            if ($status === 'revoked') {
                $this->pdo->prepare(
                    "UPDATE integration_devices
                     SET status = 'revoked', revoked_by_user_id = :actor, revoked_at = UTC_TIMESTAMP(), revoke_reason = :reason
                     WHERE id = :id"
                )->execute([
                    ':actor' => $actorUserId,
                    ':reason' => $reason !== null ? SecurityHelper::safeTruncate($reason, 255) : 'لغو دسترسی توسط مدیر',
                    ':id' => $deviceId,
                ]);
                $this->revokeAllDeviceTokens($deviceId, 'admin_revoked');
            } elseif ($status === 'disabled') {
                $this->pdo->prepare("UPDATE integration_devices SET status = 'disabled' WHERE id = :id")->execute([':id' => $deviceId]);
                $this->revokeAllDeviceTokens($deviceId, 'admin_disabled');
            } else {
                $this->pdo->prepare("UPDATE integration_devices SET status = 'active' WHERE id = :id")->execute([':id' => $deviceId]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->audit->logAudit(
            $status === 'revoked' ? 'device.revoked' : ($status === 'disabled' ? 'device.disabled' : 'device.enabled'),
            sprintf('وضعیت دستگاه «%s» به %s تغییر یافت.', (string) $dev['device_name'], $status),
            $status === 'revoked' ? 'security' : 'info',
            'success',
            'admin',
            $actorUserId,
            $deviceId,
            'device',
            (string) $dev['device_uid'],
            $ip
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listDevices(): array
    {
        $stmt = $this->pdo->query(
            "SELECT d.*,
                    (SELECT COUNT(*) FROM integration_sync_jobs j WHERE j.device_id = d.id AND j.status = 'failed') AS failed_jobs,
                    (SELECT COUNT(*) FROM integration_sync_jobs j WHERE j.device_id = d.id AND j.status = 'completed') AS completed_jobs
             FROM integration_devices d
             WHERE d.integration_key = 'lasercalc'
             ORDER BY d.id DESC"
        );
        $rows = $stmt !== false ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        $activeThreshold = time() - (self::ACTIVE_WINDOW_MINUTES * 60);

        $out = [];
        foreach ($rows as $row) {
            $lastSeenTs = $row['last_seen_at'] ? strtotime((string) $row['last_seen_at'] . ' UTC') : 0;
            $out[] = [
                'id' => (int) $row['id'],
                'deviceUid' => (string) $row['device_uid'],
                'deviceName' => (string) $row['device_name'],
                'hostname' => $row['hostname'],
                'osInfo' => $row['os_info'],
                'appVersion' => $row['app_version'],
                'status' => (string) $row['status'],
                'healthStatus' => (string) $row['health_status'],
                'isCurrentlyOnline' => $row['status'] === 'active' && $lastSeenTs >= $activeThreshold,
                'lastSeenAt' => $row['last_seen_at'],
                'lastSyncSuccessAt' => $row['last_sync_success_at'],
                'lastSyncErrorAt' => $row['last_sync_error_at'],
                'lastErrorMessage' => $row['last_error_message'],
                'pairedAt' => $row['paired_at'],
                'revokedAt' => $row['revoked_at'],
                'revokeReason' => $row['revoke_reason'],
                'failedJobs' => (int) ($row['failed_jobs'] ?? 0),
                'completedJobs' => (int) ($row['completed_jobs'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listActivePairingCodes(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, code_hint, intended_device_name, expires_at, created_at
             FROM integration_pairing_codes
             WHERE integration_key = 'lasercalc'
               AND used_at IS NULL
               AND revoked_at IS NULL
               AND expires_at > UTC_TIMESTAMP()
             ORDER BY id DESC
             LIMIT 20"
        );
        $rows = $stmt !== false ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'codeHint' => (string) $r['code_hint'],
            'intendedDeviceName' => (string) $r['intended_device_name'],
            'expiresAt' => (string) $r['expires_at'] . 'Z',
            'createdAt' => (string) $r['created_at'] . 'Z',
        ], $rows);
    }

    /**
     * @param array<string, mixed> $cfg
     * @return array<string, mixed>
     */
    private function issueTokenPair(int $deviceId, string $tokenFamily, array $cfg): array
    {
        $accessPlain = SecurityHelper::generateOpaqueToken('dnv_lc_at');
        $refreshPlain = SecurityHelper::generateOpaqueToken('dnv_lc_rt');

        $accessTtlSec = max(10, (int) $cfg['accessTokenTtlMinutes']) * 60;
        $refreshTtlSec = max(1, (int) $cfg['refreshTokenTtlDays']) * 86400;

        $accessExpires = gmdate('Y-m-d H:i:s', time() + $accessTtlSec);
        $refreshExpires = gmdate('Y-m-d H:i:s', time() + $refreshTtlSec);

        $stmt = $this->pdo->prepare(
            "INSERT INTO integration_api_tokens (device_id, token_family, token_type, token_hash, expires_at)
             VALUES (:device_id, :family, :type, :hash, :expires)"
        );
        $stmt->execute([
            ':device_id' => $deviceId,
            ':family' => $tokenFamily,
            ':type' => 'access',
            ':hash' => $this->security->hashSecret($accessPlain),
            ':expires' => $accessExpires,
        ]);
        $stmt->execute([
            ':device_id' => $deviceId,
            ':family' => $tokenFamily,
            ':type' => 'refresh',
            ':hash' => $this->security->hashSecret($refreshPlain),
            ':expires' => $refreshExpires,
        ]);

        return [
            'tokenType' => 'Bearer',
            'accessToken' => $accessPlain,
            'accessTokenExpiresAt' => $accessExpires . 'Z',
            'refreshToken' => $refreshPlain,
            'refreshTokenExpiresAt' => $refreshExpires . 'Z',
            'expiresIn' => $accessTtlSec,
        ];
    }

    private function verifyReplayHeaders(int $deviceId, ?string $tsHeader, ?string $nonceHeader): void
    {
        if ($tsHeader === null || $nonceHeader === null || !ctype_digit(trim($tsHeader))) {
            throw new RuntimeException('هدرهای محافظت در برابر تکرار درخواست نامعتبر هستند.', 401);
        }

        $ts = (int) trim($tsHeader);
        if (abs(time() - $ts) > self::MAX_CLOCK_SKEW_SECONDS) {
            throw new RuntimeException('زمان درخواست خارج از بازه مجاز سرور است.', 401);
        }

        $nonce = trim($nonceHeader);
        if (!preg_match('/^[A-Za-z0-9._\-]{16,128}$/', $nonce)) {
            throw new RuntimeException('شناسه یکتای درخواست (Nonce) نامعتبر است.', 401);
        }

        $nonceHash = hash('sha256', $nonce);
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO integration_request_nonces (device_id, nonce_hash, expires_at)
             VALUES (:device_id, :nonce_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE))'
        );
        $stmt->execute([':device_id' => $deviceId, ':nonce_hash' => $nonceHash]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('درخواست تکراری شناسایی و رد شد.', 409);
        }

        if (random_int(1, 50) === 1) {
            $this->pdo->exec('DELETE FROM integration_request_nonces WHERE expires_at < UTC_TIMESTAMP()');
        }
    }

    private function revokeTokenFamily(string $family, string $reason): void
    {
        $this->pdo->prepare(
            'UPDATE integration_api_tokens
             SET revoked_at = UTC_TIMESTAMP(), revoke_reason = :reason
             WHERE token_family = :family AND revoked_at IS NULL'
        )->execute([':reason' => $reason, ':family' => $family]);
    }

    private function revokeAllDeviceTokens(int $deviceId, string $reason): void
    {
        $this->pdo->prepare(
            'UPDATE integration_api_tokens
             SET revoked_at = UTC_TIMESTAMP(), revoke_reason = :reason
             WHERE device_id = :device_id AND revoked_at IS NULL'
        )->execute([':reason' => $reason, ':device_id' => $deviceId]);
    }
}
