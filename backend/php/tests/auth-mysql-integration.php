<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/autoload.php';

use Denavand\Auth\AuthMiddleware;
use Denavand\Auth\AuthService;
use Denavand\Auth\SmsProviderInterface;

final class TestSmsProvider implements SmsProviderInterface
{
    public string $lastMessage = '';
    public function send(string $mobile, string $message): void { $this->lastMessage = $message; }
    public function code(): string
    {
        if (!preg_match('/([0-9]{6})/', $this->lastMessage, $m)) throw new RuntimeException('SMS OTP was not generated.');
        return $m[1];
    }
}

$dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_NAME') ?: 'denavand_test');
$pdo = new PDO($dsn, getenv('DB_USER') ?: 'root', getenv('DB_PASSWORD') ?: 'root', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$sms = new TestSmsProvider();
$service = new AuthService($pdo, $sms, random_bytes(32), 3600, 300);

$service->requestOtp('09121234567', 'register', '127.0.0.1');
$registerCode = $sms->code();
if (!$service->verifyOtpCode('09121234567', 'register', $registerCode)) {
    throw new RuntimeException('Valid registration OTP was rejected.');
}
$registered = $service->register('09121234567', 'TestPass123', $registerCode, '127.0.0.1', 'CI');
if (($registered['user']['role'] ?? '') !== 'customer' || !$service->authenticate($registered['sessionToken'])) {
    throw new RuntimeException('Customer registration/session test failed.');
}
$service->logout($registered['sessionToken']);
if ($service->authenticate($registered['sessionToken']) !== null) {
    throw new RuntimeException('Revoked customer session remained valid.');
}

$roles = ['owner', 'customer_support', 'order_manager'];
foreach ($roles as $index => $role) {
    $mobile = '0913000000' . ($index + 1);
    $stmt = $pdo->prepare('INSERT INTO users (mobile,password_hash,role,mobile_verified_at) VALUES (?,?,?,UTC_TIMESTAMP())');
    $stmt->execute([$mobile, password_hash('AdminPass123', PASSWORD_DEFAULT), $role]);
    $adminUserId = (int) $pdo->lastInsertId();

    // Public OTP issuance must not allow an admin to bypass the password step.
    try {
        $service->requestOtp($mobile, 'admin_login', '127.0.0.1', $adminUserId);
        throw new RuntimeException('Admin SMS OTP was issued without prior password verification.');
    } catch (RuntimeException $e) {
        if ((int) $e->getCode() !== 403) throw $e;
    }

    $login = $service->login($mobile, 'AdminPass123', '127.0.0.1', 'CI');
    if (empty($login['requiresSmsOtp']) || isset($login['sessionToken'])) {
        throw new RuntimeException('Admin login bypassed mandatory SMS challenge for role ' . $role . '.');
    }
    $admin = $service->completeAdminLogin($mobile, $sms->code(), '127.0.0.1', 'CI');
    $authenticatedAdmin = $service->authenticate($admin['sessionToken']);
    if (empty($admin['verifiedBySms']) || ($admin['user']['role'] ?? '') !== $role
        || !$authenticatedAdmin || ($authenticatedAdmin['authLevel'] ?? '') !== 'sms_2fa') {
        throw new RuntimeException('Admin SMS verification/session assurance test failed for role ' . $role . '.');
    }
    $_COOKIE['denavand_session'] = $admin['sessionToken'];
    $middleware = new AuthMiddleware($service, 'https://example.com');
    $permission = $role === 'owner' ? 'payment_gateways.manage'
        : ($role === 'customer_support' ? 'customers.read' : 'orders.update_status');
    $actor = $middleware->requireAdminPermission($permission);
    if (($actor['role'] ?? '') !== $role) {
        throw new RuntimeException('RBAC allowed permission test failed for role ' . $role . '.');
    }
}

if (AuthMiddleware::roleCan('customer_support', 'orders.update_status')) {
    throw new RuntimeException('Customer support must not change order status.');
}
if (AuthMiddleware::roleCan('order_manager', 'payment_gateways.manage')) {
    throw new RuntimeException('Order manager must not manage payment gateways.');
}
if (AuthMiddleware::roleCan('customer', 'orders.read')) {
    throw new RuntimeException('Customer role must not receive admin permissions.');
}
if (!AuthMiddleware::roleCan('owner', 'payment_gateways.manage')) {
    throw new RuntimeException('Owner payment permission is missing.');
}

echo "Auth MySQL integration tests passed.\n";
