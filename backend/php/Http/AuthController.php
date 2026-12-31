<?php
declare(strict_types=1);

namespace Denavand\Http;

use Denavand\Auth\AuthService;
use RuntimeException;
use Throwable;

final class AuthController
{
    public function __construct(private AuthService $auth, private string $baseUrl, private int $sessionTtl = 86400) {}

    public function register(): void
    {
        $this->requireSameOrigin();
        $b = $this->body();
        try {
            $this->issueSession($this->auth->register((string)($b['mobile'] ?? ''), (string)($b['password'] ?? ''), (string)($b['otpCode'] ?? ''), $this->ip(), $this->agent(), isset($b['displayName']) ? (string)$b['displayName'] : null));
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function login(): void
    {
        $this->requireSameOrigin();
        $b = $this->body();
        try {
            $result = $this->auth->login((string)($b['mobile'] ?? ''), (string)($b['password'] ?? ''), $this->ip(), $this->agent());
            if (!empty($result['requiresSmsOtp'])) {
                Router::json(200, ['ok' => true, 'requiresSmsOtp' => true, 'mobile' => $result['mobile']]);
                return;
            }
            $this->issueSession($result);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function requestOtp(): void
    {
        $this->requireSameOrigin();
        $b = $this->body();
        try {
            $purpose = (string)($b['purpose'] ?? 'register');
            $purpose = $purpose === 'reset_password' ? 'password_reset' : $purpose;
            // Admin OTP challenges may only be issued after successful password verification in login().
            if ($purpose === 'admin_login') {
                throw new RuntimeException('برای دریافت کد ورود مدیر، ابتدا باید رمز عبور را تأیید کنید.', 403);
            }
            $this->auth->requestOtp((string)($b['mobile'] ?? ''), $purpose, $this->ip());
            Router::json(200, ['ok' => true, 'message' => 'کد تأیید ارسال شد.']);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function verifyOtp(): void
    {
        $this->requireSameOrigin();
        $b = $this->body();
        try {
            $purpose = (string)($b['purpose'] ?? 'register');
            $mappedPurpose = $purpose === 'reset_password' ? 'password_reset' : $purpose;
            $code = (string)($b['code'] ?? $b['otpCode'] ?? '');
            if ($mappedPurpose === 'customer_login') {
                $result = $this->auth->completeCustomerLogin((string)($b['mobile'] ?? ''), $code, $this->ip(), $this->agent());
                $this->issueSession($result);
                return;
            }
            if ($mappedPurpose !== 'admin_login') {
                $verified = in_array($mappedPurpose, ['register', 'password_reset'], true)
                    && $this->auth->verifyOtpCode((string)($b['mobile'] ?? ''), $mappedPurpose, $code);
                Router::json($verified ? 200 : 422, ['ok' => $verified, 'verified' => $verified, 'message' => $verified ? 'کد تأیید معتبر است.' : 'کد تأیید معتبر نیست یا منقضی شده است.']);
                return;
            }
            $result = $this->auth->completeAdminLogin((string)($b['mobile'] ?? ''), $code, $this->ip(), $this->agent());
            $this->issueSession($result);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function resetPassword(): void
    {
        $this->requireSameOrigin();
        $b = $this->body();
        try {
            $this->auth->resetPassword((string)($b['mobile'] ?? ''), (string)($b['otpCode'] ?? ''), (string)($b['newPassword'] ?? ''), $this->ip());
            Router::json(200, ['ok' => true, 'message' => 'رمز عبور با موفقیت تغییر کرد.']);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function me(): void
    {
        $user = $this->auth->authenticate($_COOKIE['denavand_session'] ?? null);
        if (!$user) { Router::json(401, ['ok' => false, 'message' => 'نشست معتبر نیست.']); return; }
        unset($user['sessionId']);
        Router::json(200, ['ok' => true, 'authenticated' => true, 'verifiedByServer' => true, 'user' => $user]);
    }

    public function logout(): void
    {
        $this->requireSameOrigin();
        $this->auth->logout($_COOKIE['denavand_session'] ?? null);
        $this->clearCookie();
        Router::json(200, ['ok' => true]);
    }

    private function issueSession(array $result): void
    {
        $token = (string)($result['sessionToken'] ?? '');
        if ($token === '') throw new RuntimeException('نشست امن ایجاد نشد.');
        $secure = strtolower((string)parse_url($this->baseUrl, PHP_URL_SCHEME)) === 'https';
        setcookie('denavand_session', $token, [
            'expires' => time() + max(900, $this->sessionTtl),
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($result['sessionToken']);
        Router::json(200, ['ok' => true, 'authenticated' => true, 'verifiedByServer' => true] + $result);
    }

    private function clearCookie(): void
    {
        $secure = strtolower((string)parse_url($this->baseUrl, PHP_URL_SCHEME)) === 'https';
        setcookie('denavand_session', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    }

    private function requireSameOrigin(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $expected = rtrim($this->baseUrl, '/');
        if (!is_string($origin) || rtrim($origin, '/') !== $expected) {
            Router::json(403, ['ok' => false, 'code' => 'ORIGIN_REJECTED', 'message' => 'مبدأ درخواست معتبر نیست.']);
            exit;
        }
    }

    private function body(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || strlen($raw) > 32768) throw new RuntimeException('درخواست نامعتبر است.', 400);
        $data = json_decode($raw, true);
        if (!is_array($data)) throw new RuntimeException('بدنه JSON معتبر نیست.', 400);
        return $data;
    }

    private function fail(Throwable $e): void
    {
        $status = (int)$e->getCode();
        if ($status < 400 || $status > 599) $status = 500;
        $message = $status >= 500 ? 'خطای داخلی سرویس احراز هویت.' : $e->getMessage();
        Router::json($status, ['ok' => false, 'message' => $message]);
    }

    private function ip(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    private function agent(): ?string
    {
        $agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        return is_string($agent) ? substr($agent, 0, 255) : null;
    }
}
