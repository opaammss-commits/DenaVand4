<?php
declare(strict_types=1);

namespace Denavand\Auth;

use Denavand\Http\Router;

final class AuthMiddleware
{
    private const ADMIN_ROLES = ['owner', 'customer_support', 'order_manager'];

    private const ROLE_PERMISSIONS = [
        'owner' => ['*'],
        'customer_support' => ['orders.read', 'customers.read', 'customers.update', 'support.manage', 'lasercalc.view'],
        'order_manager' => ['orders.read', 'orders.update_status', 'products.read', 'inventory.read', 'inventory.manage', 'production.manage', 'lasercalc.view'],
    ];

    public function __construct(private AuthService $auth, private string $baseUrl) {}

    public function currentUser(): ?array
    {
        $token = $_COOKIE['denavand_session'] ?? null;
        return is_string($token) && $token !== '' ? $this->auth->authenticate($token) : null;
    }

    public function optionalUser(): ?array
    {
        return $this->currentUser();
    }

    public function requireCustomerSession(): array
    {
        $user = $this->currentUser();
        if (!$user) {
            Router::json(401, ['ok'=>false,'code'=>'AUTH_REQUIRED','message'=>'برای مشاهده سفارش‌ها وارد حساب کاربری شوید.']);
            exit;
        }
        if (($user['role'] ?? '') !== 'customer') {
            Router::json(403, ['ok'=>false,'code'=>'CUSTOMER_ACCESS_REQUIRED','message'=>'این بخش فقط برای حساب مشتریان است.']);
            exit;
        }
        return $user;
    }

    /** Returns the authenticated admin actor or terminates the request with a safe JSON error. */
    public function requireAdminPermission(string $permission): array
    {
        $user = $this->currentUser();
        if (!$user) {
            Router::json(401, ['ok' => false, 'code' => 'AUTH_REQUIRED', 'message' => 'برای ادامه وارد حساب مدیر شوید.']);
            exit;
        }
        if (!in_array((string)$user['role'], self::ADMIN_ROLES, true) || ($user['authLevel'] ?? '') !== 'sms_2fa') {
            Router::json(403, ['ok' => false, 'code' => 'ADMIN_2FA_REQUIRED', 'message' => 'ورود مدیریتی تأییدشده با پیامک الزامی است.']);
            exit;
        }
        if (!self::roleCan((string)$user['role'], $permission)) {
            Router::json(403, ['ok' => false, 'code' => 'PERMISSION_DENIED', 'message' => 'نقش کاربری شما مجوز این عملیات را ندارد.']);
            exit;
        }
        return ['userId' => (int)$user['id'], 'ip' => $this->clientIp(), 'role' => (string)$user['role']];
    }

    public static function roleCan(string $role, string $permission): bool
    {
        $permissions = self::ROLE_PERMISSIONS[$role] ?? [];
        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
    }

    /** Use for cookie-authenticated state changes, alongside the permission check. */
    public function verifySameOrigin(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if (!is_string($origin) || rtrim($origin, '/') !== rtrim($this->baseUrl, '/')) {
            Router::json(403, ['ok' => false, 'code' => 'ORIGIN_REJECTED', 'message' => 'مبدأ درخواست معتبر نیست.']);
            exit;
        }
    }

    private function clientIp(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }
}
