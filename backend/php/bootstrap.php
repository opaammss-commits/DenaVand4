<?php
declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

use Denavand\Auth\AuthMiddleware;
use Denavand\Auth\AuthService;
use Denavand\Auth\DisabledSmsProvider;
use Denavand\Auth\JsonHttpSmsProvider;
use Denavand\Auth\OwnerBootstrapService;
use Denavand\Config;
use Denavand\Database;
use Denavand\Http\AuthController;
use Denavand\Http\OwnerBootstrapController;
use Denavand\Http\Router;

$config = Config::load();
$timezone = (string) $config->get('app.timezone', 'Asia/Tehran');
if (in_array($timezone, timezone_identifiers_list(), true)) {
    date_default_timezone_set($timezone);
}

$pdo = Database::connect($config);
$router = new Router();
$baseUrl = rtrim($config->requireString('app.base_url'), '/');
if (strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME)) !== 'https') {
    throw new RuntimeException('Production application base URL must use HTTPS.');
}

$router->add('GET', '/api/health', static function () use ($pdo): void {
    $pdo->query('SELECT 1')->fetchColumn();
    Router::json(200, ['ok' => true, 'service' => 'denavand-api', 'database' => 'connected', 'time' => gmdate('c')]);
});

$keyEncoded = $config->requireString('security.app_key');
$appKey = base64_decode($keyEncoded, true);
if (!is_string($appKey) || strlen($appKey) !== 32) {
    throw new RuntimeException('security.app_key must be a base64-encoded 32-byte key.');
}

$smsEnabled = (bool) $config->get('sms.enabled', false);
$smsProviderKey = (string) $config->get('sms.provider', 'disabled');
if ($smsEnabled && $smsProviderKey === 'ippanel_pattern') {\n    $sms = new IppanelPatternSmsProvider(\n        $config->requireString('sms.api_key'),\n        $config->requireString('sms.sender'),\n        $config->requireString('sms.pattern_code')\n    );\n} elseif ($smsEnabled && $smsProviderKey === 'ippanel_pattern') {
    $sms = new IppanelPatternSmsProvider(
        $config->requireString('sms.api_key'),
        $config->requireString('sms.sender'),
        $config->requireString('sms.pattern_code')
    );
} elseif ($smsEnabled && $smsProviderKey === 'generic_json') {
    $sms = new JsonHttpSmsProvider(
        $config->requireString('sms.api_url'),
        $config->requireString('sms.api_key'),
        $config->requireString('sms.sender')
    );
} else {
    // Fail closed: OTPs are never returned to the browser or silently accepted.
    $sms = new DisabledSmsProvider();
}

$sessionTtl = max(900, (int) $config->get('security.session_ttl_seconds', 86400));
$adminChallengeTtl = max(60, (int) $config->get('security.admin_2fa_ttl_seconds', 300));
$auth = new AuthService($pdo, $sms, $appKey, $sessionTtl, $adminChallengeTtl);
$authController = new AuthController($auth, $baseUrl, $sessionTtl);
$ownerBootstrapHash = (string) $config->get('security.owner_bootstrap_token_hash', '');
if ($ownerBootstrapHash !== '') {
    $ownerBootstrap = new OwnerBootstrapController(new OwnerBootstrapService($pdo), $baseUrl, $ownerBootstrapHash);
    $router->add('POST', '/api/auth/owner/bootstrap', static fn () => $ownerBootstrap->create());
}
$authMiddleware = new AuthMiddleware($auth, $baseUrl);

$router->add('POST', '/api/auth/register', static fn () => $authController->register());
$router->add('POST', '/api/auth/login', static fn () => $authController->login());
$router->add('POST', '/api/auth/logout', static fn () => $authController->logout());
$router->add('GET', '/api/auth/me', static fn () => $authController->me());
$router->add('POST', '/api/auth/password/reset', static fn () => $authController->resetPassword());
$router->add('POST', '/api/auth/phone/request-otp', static fn () => $authController->requestOtp());
$router->add('POST', '/api/auth/phone/verify-otp', static fn () => $authController->verifyOtp());

return ['config' => $config, 'pdo' => $pdo, 'router' => $router, 'auth' => $auth, 'authMiddleware' => $authMiddleware];
