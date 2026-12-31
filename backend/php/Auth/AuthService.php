<?php
declare(strict_types=1);

namespace Denavand\Auth;

use PDO;
use RuntimeException;
use Throwable;

final class AuthService
{
    private const ADMIN_ROLES = ['owner', 'customer_support', 'order_manager'];

    public function __construct(
        private PDO $pdo,
        private SmsProviderInterface $sms,
        private string $appKey,
        private int $sessionTtl = 86400,
        private int $adminChallengeTtl = 300
    ) {
        if (strlen($appKey) < 32) {
            throw new RuntimeException('Authentication signing key is not configured safely.');
        }
    }

    public function register(string $mobile, string $password, string $otp, ?string $ip, ?string $agent, ?string $displayName = null): array
    {
        $mobile = self::normalizeMobile($mobile);
        self::validatePassword($password);
        $this->pdo->beginTransaction();
        try {
            $this->consumeOtp($mobile, 'register', $otp);
            $stmt = $this->pdo->prepare('SELECT id FROM users WHERE mobile = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$mobile]);
            if ($stmt->fetchColumn()) {
                throw new RuntimeException('این شماره موبایل قبلاً ثبت شده است.', 409);
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($hash)) {
                throw new RuntimeException('امکان ساخت رمز عبور امن وجود ندارد.');
            }
            $stmt = $this->pdo->prepare(
                "INSERT INTO users (mobile,password_hash,role,display_name,mobile_verified_at,password_changed_at)
                 VALUES (?,?,'customer',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())"
            );
            $name = trim((string)$displayName);
            $name = $name !== '' ? (function_exists('mb_substr') ? mb_substr($name, 0, 120, 'UTF-8') : substr($name, 0, 120)) : null;
            $stmt->execute([$mobile, $hash, $name]);
            $userId = (int) $this->pdo->lastInsertId();
            $user = $this->loadUser($userId);
            $session = $this->createSession($userId, $ip, $agent);
            $this->audit($userId, 'customer_registered', $ip);
            $this->pdo->commit();
            return ['user' => $this->publicUser($user), 'sessionToken' => $session];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Customer login creates a session immediately; admin login always requires SMS OTP. */
    public function login(string $mobile, string $password, ?string $ip, ?string $agent): array
    {
        $mobile = self::normalizeMobile($mobile);
        $this->enforceRateLimit($mobile, 'login', $ip);
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE mobile = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$mobile]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || !password_verify($password, (string) $user['password_hash'])) {
            $this->audit(isset($user['id']) ? (int) $user['id'] : null, 'login_failed', $ip);
            throw new RuntimeException('شماره موبایل یا رمز عبور صحیح نیست.', 401);
        }
        if (in_array((string) $user['role'], self::ADMIN_ROLES, true)) {
            $this->requestOtp($mobile, 'admin_login', $ip, (int) $user['id']);
            $this->audit((int) $user['id'], 'admin_sms_challenge_issued', $ip);
            return ['requiresSmsOtp' => true, 'mobile' => $mobile];
        }
        $session = $this->createSession((int) $user['id'], $ip, $agent);
        $this->markLogin((int) $user['id']);
        return ['requiresSmsOtp' => false, 'user' => $this->publicUser($user), 'sessionToken' => $session];
    }

    public function completeAdminLogin(string $mobile, string $otp, ?string $ip, ?string $agent): array
    {
        $mobile = self::normalizeMobile($mobile);
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("SELECT * FROM users WHERE mobile = ? AND is_active = 1 LIMIT 1 FOR UPDATE");
            $stmt->execute([$mobile]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$user || !in_array((string) $user['role'], self::ADMIN_ROLES, true)) {
                throw new RuntimeException('درخواست ورود مدیر معتبر نیست.', 401);
            }
            $this->consumeOtp($mobile, 'admin_login', $otp);
            $session = $this->createSession((int) $user['id'], $ip, $agent, true);
            $this->markLogin((int) $user['id']);
            $this->audit((int) $user['id'], 'admin_login_sms_verified', $ip);
            $this->pdo->commit();
            return ['user' => $this->publicUser($user), 'sessionToken' => $session, 'verifiedBySms' => true];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function completeCustomerLogin(string $mobile, string $otp, ?string $ip, ?string $agent): array
    {
        $mobile = self::normalizeMobile($mobile);
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("SELECT * FROM users WHERE mobile = ? AND is_active = 1 LIMIT 1 FOR UPDATE");
            $stmt->execute([$mobile]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$user || (string)$user['role'] !== 'customer') {
                throw new RuntimeException('درخواست ورود مشتری معتبر نیست.', 401);
            }
            $this->consumeOtp($mobile, 'customer_login', $otp);
            $session = $this->createSession((int)$user['id'], $ip, $agent, true);
            $this->markLogin((int)$user['id']);
            $this->audit((int)$user['id'], 'customer_login_sms_verified', $ip);
            $this->pdo->commit();
            return ['user' => $this->publicUser($user), 'sessionToken' => $session, 'verifiedBySms' => true];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function requestOtp(string $mobile, string $purpose, ?string $ip, ?int $userId = null): void
    {
        $mobile = self::normalizeMobile($mobile);
        if (!in_array($purpose, ['register', 'password_reset', 'admin_login', 'customer_login'], true)) {
            throw new RuntimeException('درخواست پیامک معتبر نیست.', 422);
        }
        if ($purpose === 'register' && $this->userExists($mobile)) {
            throw new RuntimeException('این شماره موبایل قبلاً ثبت شده است.', 409);
        }
        if ($purpose === 'password_reset' && !$this->userExists($mobile)) {
            // Avoid account enumeration: return the same outward response without sending an OTP.
            return;
        }
        if ($purpose === 'admin_login' && !$this->userExists($mobile)) {
            throw new RuntimeException('درخواست ورود مدیر معتبر نیست.', 401);
        }
        $rateLimitChecked = false;
        if ($purpose === 'customer_login') {
            $this->enforceRateLimit($mobile, $purpose, $ip);
            $rateLimitChecked = true;
            $stmt = $this->pdo->prepare("SELECT id,role,is_active FROM users WHERE mobile=? LIMIT 1");
            $stmt->execute([$mobile]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$u || !(int)$u['is_active'] || (string)$u['role'] !== 'customer') {
                // Keep the outward OTP response indistinguishable to reduce account enumeration.
                return;
            }
            $userId = (int)$u['id'];
        }
        if ($purpose === 'admin_login') {
            $stmt = $this->pdo->prepare("SELECT id,role,is_active FROM users WHERE mobile=? LIMIT 1");
            $stmt->execute([$mobile]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$u || !(int) $u['is_active'] || !in_array((string) $u['role'], self::ADMIN_ROLES, true)) {
                throw new RuntimeException('درخواست ورود مدیر معتبر نیست.', 401);
            }
            $userId = (int) $u['id'];
        }
        if (!$rateLimitChecked) $this->enforceRateLimit($mobile, $purpose, $ip);
        $code = (string) random_int(100000, 999999);
        $hash = hash_hmac('sha256', $code, $this->appKey);
        $ttl = $purpose === 'admin_login' ? max(60, $this->adminChallengeTtl) : 300;
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $ttl);
        $stmt = $this->pdo->prepare(
            'INSERT INTO auth_otp_challenges (user_id,mobile,purpose,code_hash,expires_at,request_ip)
             VALUES (?,?,?,?,?,?)'
        );
        $stmt->execute([$userId, $mobile, $purpose, $hash, $expiresAt, $ip]);
        $message = 'کد تأیید دِناوند: ' . $code . ' — اعتبار: ۵ دقیقه';
        try {
            $this->sms->send($mobile, $message);
        } catch (Throwable $e) {
            $id = (int) $this->pdo->lastInsertId();
            $del = $this->pdo->prepare('DELETE FROM auth_otp_challenges WHERE id = ? AND consumed_at IS NULL');
            $del->execute([$id]);
            throw new RuntimeException('ارسال پیامک تأیید انجام نشد؛ تنظیمات سرویس پیامک را بررسی کنید.', 503, $e);
        }
    }

    public function resetPassword(string $mobile, string $otp, string $newPassword, ?string $ip): void
    {
        $mobile = self::normalizeMobile($mobile);
        self::validatePassword($newPassword);
        $this->pdo->beginTransaction();
        try {
            $this->consumeOtp($mobile, 'password_reset', $otp);
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $stmt = $this->pdo->prepare('UPDATE users SET password_hash=?,password_changed_at=UTC_TIMESTAMP() WHERE mobile=? AND is_active=1');
            $stmt->execute([$hash, $mobile]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('امکان بازیابی رمز عبور وجود ندارد.', 404);
            $stmt = $this->pdo->prepare('UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP() WHERE user_id=(SELECT id FROM users WHERE mobile=?) AND revoked_at IS NULL');
            $stmt->execute([$mobile]);
            $stmt = $this->pdo->prepare('SELECT id FROM users WHERE mobile=?');
            $stmt->execute([$mobile]);
            $this->audit((int) $stmt->fetchColumn(), 'password_reset', $ip);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function authenticate(?string $plainToken): ?array
    {
        if (!is_string($plainToken) || strlen($plainToken) < 40 || strlen($plainToken) > 128) return null;
        $hash = hash('sha256', $plainToken);
        $stmt = $this->pdo->prepare(
            'SELECT u.id,u.mobile,u.role,u.display_name,u.is_active,s.id AS session_id,s.auth_level
             FROM auth_sessions s JOIN users u ON u.id=s.user_id
             WHERE s.token_hash=? AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() AND u.is_active=1 LIMIT 1'
        );
        $stmt->execute([$hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $this->pdo->prepare('UPDATE auth_sessions SET last_seen_at=UTC_TIMESTAMP() WHERE id=?')->execute([(int) $row['session_id']]);
        return $this->publicUser($row) + ['sessionId' => (int) $row['session_id'], 'authLevel' => (string) $row['auth_level']];
    }

    public function logout(?string $plainToken): void
    {
        if (!is_string($plainToken) || $plainToken === '') return;
        $stmt = $this->pdo->prepare('UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP() WHERE token_hash=? AND revoked_at IS NULL');
        $stmt->execute([hash('sha256', $plainToken)]);
    }

    public static function normalizeMobile(string $mobile): string
    {
        $mobile = preg_replace('/[\s\-()]+/', '', trim($mobile)) ?? '';
        if (str_starts_with($mobile, '+98')) $mobile = '0' . substr($mobile, 3);
        elseif (str_starts_with($mobile, '0098')) $mobile = '0' . substr($mobile, 4);
        elseif (str_starts_with($mobile, '98')) $mobile = '0' . substr($mobile, 2);
        if (!preg_match('/^09[0-9]{9}$/', $mobile)) {
            throw new RuntimeException('شماره موبایل معتبر نیست.', 422);
        }
        return $mobile;
    }

    public function verifyOtpCode(string $mobile, string $purpose, string $otp): bool
    {
        $mobile = self::normalizeMobile($mobile);
        if (!preg_match('/^[0-9]{6}$/', $otp)) return false;
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT id,code_hash,attempts FROM auth_otp_challenges
                 WHERE mobile=? AND purpose=? AND consumed_at IS NULL AND expires_at>UTC_TIMESTAMP()
                 ORDER BY id DESC LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([$mobile, $purpose]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)$row['attempts'] >= 5) {
                $this->pdo->commit();
                return false;
            }
            $valid = hash_equals((string)$row['code_hash'], hash_hmac('sha256', $otp, $this->appKey));
            if (!$valid) {
                $this->pdo->prepare('UPDATE auth_otp_challenges SET attempts=attempts+1 WHERE id=?')->execute([(int)$row['id']]);
            }
            $this->pdo->commit();
            return $valid;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    private function consumeOtp(string $mobile, string $purpose, string $otp): void
    {
        if (!preg_match('/^[0-9]{6}$/', $otp)) throw new RuntimeException('کد تأیید معتبر نیست.', 401);
        $stmt = $this->pdo->prepare(
            'SELECT id,code_hash,attempts FROM auth_otp_challenges
             WHERE mobile=? AND purpose=? AND consumed_at IS NULL AND expires_at>UTC_TIMESTAMP()
             ORDER BY id DESC LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$mobile, $purpose]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int) $row['attempts'] >= 5) throw new RuntimeException('کد تأیید نامعتبر یا منقضی شده است.', 401);
        $expected = hash_hmac('sha256', $otp, $this->appKey);
        if (!hash_equals((string) $row['code_hash'], $expected)) {
            $this->pdo->prepare('UPDATE auth_otp_challenges SET attempts=attempts+1 WHERE id=?')->execute([(int) $row['id']]);
            // Preserve the failed-attempt counter even when the caller opened a transaction.
            if ($this->pdo->inTransaction()) $this->pdo->commit();
            throw new RuntimeException('کد تأیید نامعتبر یا منقضی شده است.', 401);
        }
        $this->pdo->prepare('UPDATE auth_otp_challenges SET consumed_at=UTC_TIMESTAMP() WHERE id=?')->execute([(int) $row['id']]);
    }

    private function enforceRateLimit(string $mobile, string $purpose, ?string $ip): void
    {
        $inputs = [$purpose . '|mobile|' . $mobile];
        if ($ip !== null && $ip !== '') {
            $inputs[] = $purpose . '|ip|' . $ip;
            $inputs[] = $purpose . '|pair|' . $mobile . '|' . $ip;
        }
        $buckets = array_values(array_unique(array_map(
            fn (string $value): string => hash_hmac('sha256', $value, $this->appKey),
            $inputs
        )));
        $action = 'auth:' . $purpose;
        $this->pdo->beginTransaction();
        try {
            $upsert = $this->pdo->prepare(
                'INSERT INTO auth_rate_limits (bucket_hash,action_key,window_started_at,hit_count)
                 VALUES (?, ?, UTC_TIMESTAMP(), 1)
                 ON DUPLICATE KEY UPDATE
                   hit_count=IF(window_started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE),1,hit_count+1),
                   window_started_at=IF(window_started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE),UTC_TIMESTAMP(),window_started_at)'
            );
            $lookup = $this->pdo->prepare('SELECT hit_count FROM auth_rate_limits WHERE bucket_hash=? AND action_key=?');
            foreach ($buckets as $bucket) {
                $upsert->execute([$bucket, $action]);
                $lookup->execute([$bucket, $action]);
                if ((int) $lookup->fetchColumn() > 5) {
                    throw new RuntimeException('تعداد درخواست‌های احراز هویت بیش از حد مجاز است.', 429);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    private function createSession(int $userId, ?string $ip, ?string $agent, bool $smsVerified = false): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $expiresAt = gmdate('Y-m-d H:i:s', time() + max(900, $this->sessionTtl));
        $stmt = $this->pdo->prepare(
            'INSERT INTO auth_sessions (user_id,token_hash,ip_address,user_agent,auth_level,expires_at) VALUES (?,?,?,?,?,?)'
        );
        $stmt->execute([$userId, hash('sha256', $token), $ip, $agent !== null ? substr($agent, 0, 255) : null, $smsVerified ? 'sms_2fa' : 'password', $expiresAt]);
        return $token;
    }

    private function loadUser(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT id,mobile,role,display_name,is_active FROM users WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('حساب کاربری یافت نشد.', 404);
        return $row;
    }

    private function userExists(string $mobile): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM users WHERE mobile=? LIMIT 1');
        $stmt->execute([$mobile]);
        return (bool) $stmt->fetchColumn();
    }

    private function markLogin(int $userId): void
    {
        $this->pdo->prepare('UPDATE users SET last_login_at=UTC_TIMESTAMP() WHERE id=?')->execute([$userId]);
    }

    private function audit(?int $userId, string $event, ?string $ip): void
    {
        $this->pdo->prepare('INSERT INTO auth_audit_logs (user_id,event_key,ip_address) VALUES (?,?,?)')->execute([$userId, $event, $ip]);
    }

    private function publicUser(array $row): array
    {
        return ['id' => (int) $row['id'], 'mobile' => (string) $row['mobile'], 'role' => (string) $row['role'], 'displayName' => $row['display_name'] ?? null];
    }

    private static function validatePassword(string $password): void
    {
        if (strlen($password) < 8 || strlen($password) > 128 || !preg_match('/[A-Za-z\\x{0600}-\\x{06FF}]/u', $password) || !preg_match('/[0-9]/', $password)) {
            throw new RuntimeException('رمز عبور باید حداقل ۸ نویسه و ترکیبی از حروف و عدد باشد.', 422);
        }
    }
}
