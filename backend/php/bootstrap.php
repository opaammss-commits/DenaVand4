<?php
declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

use Denavand\Auth\AuthMiddleware;
use Denavand\Auth\AuthService;
use Denavand\Catalog\CatalogRepository;
use Denavand\Catalog\MediaStorageService;
use Denavand\Auth\DisabledSmsProvider;
use Denavand\Auth\JsonHttpSmsProvider;
use Denavand\Config;
use Denavand\Database;
use Denavand\Http\AuthController;
use Denavand\Http\CatalogController;
use Denavand\Http\MediaController;
use Denavand\Http\Router;
use Denavand\Http\OrderController;
use Denavand\Orders\DiscountService;
use Denavand\Orders\OrderRepository;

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
if ($smsEnabled && $smsProviderKey === 'generic_json') {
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
$authMiddleware = new AuthMiddleware($auth, $baseUrl);
$customerAccounts = new CustomerAccountRepository($pdo);
$customerAccountController = new CustomerAccountController($customerAccounts, $authMiddleware);
$catalogRepository = new CatalogRepository($pdo);
$catalogController = new CatalogController($catalogRepository, $authMiddleware);
$mediaStorage = new MediaStorageService((string)$config->get('media.product_upload_dir', ''), (string)$config->get('media.product_public_path', '/uploads/products'));
$mediaController = new MediaController($mediaStorage, $authMiddleware);
$discountService = new DiscountService($pdo);
$orderRepository = new OrderRepository($pdo, $discountService);
$orderController = new OrderController($orderRepository, $discountService, $authMiddleware);
$paymentController = null;
$paymentEncryptionKey = trim((string)$config->get('security.payment_encryption_key', getenv('DENAVAND_PAYMENT_ENCRYPTION_KEY') ?: ''));
$decodedPaymentKey = base64_decode($paymentEncryptionKey, true);
if (is_string($decodedPaymentKey) && strlen($decodedPaymentKey) === 32) {
    $paymentService = new PaymentService($pdo, new PaymentGatewayRegistry(), new CredentialVault($paymentEncryptionKey), $baseUrl);
    $paymentController = new PaymentController($paymentService, $baseUrl);
}
$paymentUnavailable = static function (): void {
    Router::json(503, ['ok'=>false,'code'=>'PAYMENT_NOT_CONFIGURED','message'=>'کلید رمزنگاری اطلاعات درگاه روی سرور پیکربندی نشده است.']);
};

$router->add('POST', '/api/auth/register', static fn () => $authController->register());
$router->add('POST', '/api/auth/login', static fn () => $authController->login());
$router->add('POST', '/api/auth/logout', static fn () => $authController->logout());
$router->add('GET', '/api/auth/me', static fn () => $authController->me());
$router->add('POST', '/api/auth/password/reset', static fn () => $authController->resetPassword());
$router->add('POST', '/api/auth/phone/request-otp', static fn () => $authController->requestOtp());
$router->add('POST', '/api/auth/phone/verify-otp', static fn () => $authController->verifyOtp());

$router->add('GET', '/api/catalog/products', static fn () => $catalogController->publicProducts());
$router->add('GET', '/api/catalog/products/{id}', static fn (array $p) => $catalogController->publicProduct($p['id']));
$router->add('GET', '/api/catalog/categories', static fn () => $catalogController->publicCategories());
$router->add('GET', '/api/admin/catalog/products', static fn () => $catalogController->adminProducts());
$router->add('POST', '/api/admin/catalog/products', static fn () => $catalogController->adminCreateProduct());
$router->add('PUT', '/api/admin/catalog/products/{id}', static fn (array $p) => $catalogController->adminUpdateProduct($p['id']));
$router->add('DELETE', '/api/admin/catalog/products/{id}', static fn (array $p) => $catalogController->adminDeleteProduct($p['id']));
$router->add('PATCH', '/api/admin/catalog/products/{id}/inventory', static fn (array $p) => $catalogController->adminUpdateInventory($p['id']));
$router->add('PATCH', '/api/admin/catalog/products/{id}/production', static fn (array $p) => $catalogController->adminUpdateProduction($p['id']));
$router->add('POST', '/api/admin/catalog/categories', static fn () => $catalogController->adminCreateCategory());
$router->add('PUT', '/api/admin/catalog/categories/{id}', static fn (array $p) => $catalogController->adminUpdateCategory($p['id']));
$router->add('DELETE', '/api/admin/catalog/categories/{id}', static fn (array $p) => $catalogController->adminDeleteCategory($p['id']));
$router->add('POST', '/api/admin/catalog/media', static fn () => $mediaController->uploadProductImage());

$router->add('GET', '/api/admin/payment-gateways', static function () use ($paymentController,$paymentUnavailable,$authMiddleware): void {
    if (!$paymentController) { $paymentUnavailable(); return; }
    $paymentController->adminIndex(static fn () => $authMiddleware->requireAdminPermission('payment_gateways.manage'));
});
$router->add('POST', '/api/admin/payment-gateways', static function () use ($paymentController,$paymentUnavailable,$authMiddleware): void {
    if (!$paymentController) { $paymentUnavailable(); return; }
    $paymentController->adminStore(static fn () => $authMiddleware->requireAdminPermission('payment_gateways.manage'), static fn () => $authMiddleware->verifySameOrigin());
});
$router->add('PUT', '/api/admin/payment-gateways/{id}', static function (array $p) use ($paymentController,$paymentUnavailable,$authMiddleware): void {
    if (!$paymentController) { $paymentUnavailable(); return; }
    $paymentController->adminUpdate((int)$p['id'], static fn () => $authMiddleware->requireAdminPermission('payment_gateways.manage'), static fn () => $authMiddleware->verifySameOrigin());
});
$router->add('DELETE', '/api/admin/payment-gateways/{id}', static function (array $p) use ($paymentController,$paymentUnavailable,$authMiddleware): void {
    if (!$paymentController) { $paymentUnavailable(); return; }
    $paymentController->adminDelete((int)$p['id'], static fn () => $authMiddleware->requireAdminPermission('payment_gateways.manage'), static fn () => $authMiddleware->verifySameOrigin());
});
$router->add('POST', '/api/admin/payment-gateways/{id}/test', static function (array $p) use ($paymentController,$paymentUnavailable,$authMiddleware): void {
    if (!$paymentController) { $paymentUnavailable(); return; }
    $paymentController->adminTestConnection((int)$p['id'], static fn () => $authMiddleware->requireAdminPermission('payment_gateways.manage'), static fn () => $authMiddleware->verifySameOrigin());
});
$router->add('GET', '/api/checkout/payment-methods', static function () use ($paymentController,$paymentUnavailable): void {
    if (!$paymentController) { $paymentUnavailable(); return; }
    $paymentController->publicCheckoutMethods();
});
$router->add('POST', '/api/checkout/payment', static function () use ($paymentController,$paymentUnavailable,$authMiddleware,$orderRepository): void {
    if (!$paymentController) { $paymentUnavailable(); return; }
    $paymentController->initiatePayment(
        static fn () => $authMiddleware->verifySameOrigin(),
        static function (array $body) use ($authMiddleware,$orderRepository): array {
            $user=$authMiddleware->optionalUser();
            if($user && ($user['role']??'')!=='customer')throw new RuntimeException('مدیران نمی‌توانند از مسیر تسویه‌حساب مشتری استفاده کنند.',403);
            $gatewayId=isset($body['gatewayId'])?(int)$body['gatewayId']:0;
            $body['paymentMethod']=$gatewayId>0?'gateway:'.$gatewayId:'gateway-online';
            $ip=$_SERVER['REMOTE_ADDR']??null;
            $ip=is_string($ip)&&filter_var($ip,FILTER_VALIDATE_IP)?$ip:null;
            $order=$orderRepository->createCheckoutOrder($body,$user,$ip);
            return [
                'orderId'=>(string)$order['id'],
                'amountToman'=>(int)$order['total_toman'],
                'customerMobile'=>(string)$order['customer_mobile'],
                'description'=>'DENAVAND order '.(string)$order['id'],
                'gatewayId'=>(int)($order['payment_gateway_id']??$gatewayId),
                'idempotencyKey'=>(string)$body['idempotencyKey'],
                'paymentIdempotencyKey'=>(string)($body['paymentIdempotencyKey']??$body['idempotencyKey']),
            ];
        }
    );
});
$router->add('GET', '/api/payment/callback/{provider}', static function (array $p) use ($paymentController,$paymentUnavailable,$orderRepository): void {
    if (!$paymentController) { $paymentUnavailable(); return; }
    $paymentController->handleCallback((string)$p['provider'], static function (string $orderId,array $payment) use ($orderRepository): void {
        $orderRepository->markGatewayPaymentPaid($orderId,$payment);
    });
});
$router->add('GET', '/api/checkout/payment-status', static function () use ($paymentController,$paymentUnavailable): void {
    if (!$paymentController) { $paymentUnavailable(); return; }
    $paymentController->paymentStatus();
});

$router->add('GET', '/api/checkout/settings', static fn () => $orderController->publicCheckoutSettings());
$router->add('POST', '/api/checkout/orders', static fn () => $orderController->checkout());
$router->add('GET', '/api/account/orders', static fn () => $orderController->customerOrders());
$router->add('GET', '/api/account/profile', static fn () => $customerAccountController->profile());
$router->add('PUT', '/api/account/profile', static fn () => $customerAccountController->updateProfile());
$router->add('GET', '/api/account/addresses', static fn () => $customerAccountController->addresses());
$router->add('POST', '/api/account/addresses', static fn () => $customerAccountController->createAddress());
$router->add('PUT', '/api/account/addresses/{id}', static fn (array $p) => $customerAccountController->updateAddress($p['id']));
$router->add('DELETE', '/api/account/addresses/{id}', static fn (array $p) => $customerAccountController->deleteAddress($p['id']));
$router->add('GET', '/api/admin/orders', static fn () => $orderController->adminOrders());
$router->add('GET', '/api/admin/orders/{id}', static fn (array $p) => $orderController->adminOrder($p['id']));
$router->add('PATCH', '/api/admin/orders/{id}/status', static fn (array $p) => $orderController->adminUpdateStatus($p['id']));
$router->add('PATCH', '/api/admin/orders/{id}/manual-payment', static fn (array $p) => $orderController->adminVerifyManualPayment($p['id']));
$router->add('GET', '/api/admin/customers', static fn () => $orderController->adminCustomers());
$router->add('GET', '/api/admin/settings/checkout', static fn () => $orderController->adminCheckoutSettings());
$router->add('PUT', '/api/admin/settings/checkout', static fn () => $orderController->adminSaveCheckoutSettings());
$router->add('GET', '/api/admin/discount-campaigns', static fn () => $orderController->adminDiscountCampaigns());
$router->add('POST', '/api/admin/discount-campaigns', static fn () => $orderController->adminSaveDiscountCampaign());
$router->add('PUT', '/api/admin/discount-campaigns/{id}', static fn (array $p) => $orderController->adminUpdateDiscountCampaign($p['id']));
$router->add('DELETE', '/api/admin/discount-campaigns/{id}', static fn (array $p) => $orderController->adminDeleteDiscountCampaign($p['id']));
$router->add('GET', '/api/admin/discount-settings', static fn () => $orderController->adminDiscountSettings());
$router->add('PUT', '/api/admin/discount-settings', static fn () => $orderController->adminSaveDiscountSettings());

return ['config' => $config, 'pdo' => $pdo, 'router' => $router, 'auth' => $auth, 'authMiddleware' => $authMiddleware, 'catalog' => $catalogRepository, 'orders' => $orderRepository, 'discounts' => $discountService, 'customerAccounts' => $customerAccounts];
