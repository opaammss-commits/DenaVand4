<?php
declare(strict_types=1);

use Denavand\Auth\AuthMiddleware;
use Denavand\Orders\DiscountService;
use Denavand\Orders\OrderRepository;
use Denavand\Payment\CredentialVault;
use Denavand\Payment\PaymentGatewayInterface;
use Denavand\Payment\PaymentGatewayRegistry;
use Denavand\Payment\PaymentService;

require_once __DIR__ . '/../autoload.php';

final class TestPaymentAdapter implements PaymentGatewayInterface
{
    public static int $initiateCalls = 0;
    public function getProviderKey(): string { return 'test_payment'; }
    public function getMetadata(): array
    {
        return [
            'key'=>'test_payment','name'=>'Test payment','region'=>'TEST','description'=>'CI-only adapter',
            'supportsSandbox'=>true,'supportsConnectionTest'=>true,'allowedRedirectHosts'=>['payments.test'],
            'credentialFields'=>[['name'=>'api_key','label'=>'API key','required'=>true,'secret'=>true,'placeholder'=>'test']],
        ];
    }
    public function validateCredentials(array $credentials,string $environment): array
    {
        $ok=($credentials['api_key']??'')==='test';
        return ['ok'=>$ok,'errors'=>$ok?[]:['api_key'=>'missing']];
    }
    public function testConnection(array $credentials,string $environment): array
    {
        return ['supported'=>true,'ok'=>true,'status'=>'connected','message'=>'test adapter'];
    }
    public function initiatePayment(array $context,array $credentials,string $environment): array
    {
        self::$initiateCalls++;
        $authority=(string)(9000+self::$initiateCalls);
        return ['ok'=>true,'authority'=>$authority,'redirectUrl'=>'https://payments.test/pay/'.$authority,'gatewayStatusCode'=>'OK'];
    }
    public function verifyCallback(array $transaction,array $callbackQuery,array $credentials,string $environment): array
    {
        return ['verified'=>false,'status'=>'failed','gatewayStatusCode'=>'TEST_ONLY'];
    }
}

$pdo = new PDO(
    'mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4',
    (string)getenv('DB_USER'),
    (string)getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
);

$pdo->prepare("INSERT INTO users(mobile,password_hash,role,is_active,mobile_verified_at) VALUES('09120000001',?,'owner',1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE role='owner'")->execute([password_hash('TestOwner123',PASSWORD_DEFAULT)]);
$ownerId=(int)$pdo->query("SELECT id FROM users WHERE mobile='09120000001'")->fetchColumn();
$pdo->exec("INSERT INTO products(id,code,slug,title,category_id,price_toman,stock,is_available,ready_to_ship,gallery_json,colors_json,sizes_json,size_prices_json,collections_json) VALUES('test-product','TEST-001','test-product','محصول آزمایشی','wall-art',100000,5,1,1,JSON_ARRAY(),JSON_ARRAY(),JSON_ARRAY('استاندارد'),JSON_OBJECT(),JSON_ARRAY())");
$pdo->exec("UPDATE checkout_settings SET is_configured=1,shipping_cost_toman=10,free_shipping_threshold_toman=1000000,courier_extra_toman=20,manual_transfer_enabled=1,manual_transfer_instructions='اطلاعات آزمایشی پرداخت' WHERE id=1");
$config=[
 'description'=>'integration test','application'=>'coupon','type'=>'fixed','value'=>1000,'maxDiscountAmount'=>0,
 'scope'=>'store','active'=>true,'stackable'=>false,'priority'=>10,'minOrderAmount'=>0,'minQuantity'=>1,
 'startDate'=>'','startTime'=>'00:00','endDate'=>'','endTime'=>'23:59','maxTotalUsage'=>0,
 'maxUsagePerCustomer'=>0,'firstPurchaseOnly'=>false,'eligibleProducts'=>[],'excludedProducts'=>[],
 'eligibleCategories'=>[],'eligibleCustomers'=>[]
];
$q=$pdo->prepare("INSERT INTO discount_campaigns(id,title,application,is_active,priority,config_json) VALUES('test-campaign','Test campaign','coupon',1,10,?)");
$q->execute([json_encode($config,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
$pdo->exec("INSERT INTO discount_coupons(campaign_id,code,is_active,max_usage) VALUES('test-campaign','TEST-1000',1,1)");

$discounts=new DiscountService($pdo);
$orders=new OrderRepository($pdo,$discounts);
$payload=[
 'idempotencyKey'=>'integration-test-order-key-0001',
 'shippingMethod'=>'post',
 'paymentMethod'=>'card-transfer',
 'couponCodes'=>['TEST-1000'],
 'customer'=>['name'=>'مشتری آزمایشی','phone'=>'09123456789','email'=>'test@example.ir','province'=>'تهران','city'=>'تهران','address'=>'نشانی آزمایشی کامل برای تست سفارش','postalCode'=>'1234567890','note'=>''],
 'items'=>[['productId'=>'test-product','variantKey'=>'test-product|گردویی|استاندارد|','color'=>'گردویی','size'=>'استاندارد','customText'=>'','qty'=>2,'price'=>99999999]]
];
$order=$orders->createCheckoutOrder($payload,null,'127.0.0.1');
if(($order['subtotal']??0)!==200000||($order['discountAmount']??0)!==1000||($order['shippingCost']??0)!==10||($order['total']??0)!==199010)throw new RuntimeException('Server-side order totals did not match expected authoritative values.');
if((int)$pdo->query("SELECT stock FROM products WHERE id='test-product'")->fetchColumn()!==3)throw new RuntimeException('Stock was not reserved when the order was created.');
$couponState=$pdo->query("SELECT max_usage,used_count FROM discount_coupons WHERE code='TEST-1000'")->fetch(PDO::FETCH_ASSOC);
if((int)($couponState['used_count']??0)!==1)throw new RuntimeException('Coupon redemption counter was not persisted: '.json_encode($couponState));
$again=$orders->createCheckoutOrder($payload,null,'127.0.0.1');
if(($again['id']??'')!==($order['id']??''))throw new RuntimeException('Idempotency replay created a second order.');
try{$tampered=$payload;$tampered['customer']['phone']='09123456780';$orders->createCheckoutOrder($tampered,null,'127.0.0.1');throw new RuntimeException('Idempotency key was not bound to customer identity.');}catch(RuntimeException $e){if((int)$e->getCode()!==409)throw $e;}
try{
 $second=$payload;$second['idempotencyKey']='integration-test-order-key-0002';$second['customer']['phone']='09123456780';
 $orders->createCheckoutOrder($second,null,'127.0.0.1');
 throw new RuntimeException('Coupon max usage was not enforced.');
}catch(InvalidArgumentException $e){}
$q=$pdo->query("SELECT used_count FROM discount_coupons WHERE code='TEST-1000'");
if((int)$q->fetchColumn()!==1)throw new RuntimeException('Coupon redemption count is incorrect.');
$cancelled=$orders->updateOrderStatus((string)$order['id'],'cancelled',$ownerId,'127.0.0.1','unpaid order cancellation');
if(($cancelled['status']??'')!=='cancelled')throw new RuntimeException('Unpaid order cancellation failed.');
if((int)$pdo->query("SELECT stock FROM products WHERE id='test-product'")->fetchColumn()!==5)throw new RuntimeException('Reserved stock was not restored after cancellation.');
$q=$pdo->query("SELECT used_count FROM discount_coupons WHERE code='TEST-1000'");
if((int)$q->fetchColumn()!==0)throw new RuntimeException('Coupon reservation was not released after cancellation.');
$second=$payload;$second['idempotencyKey']='integration-test-order-key-0003';$second['customer']['phone']='09123456781';
$secondOrder=$orders->createCheckoutOrder($second,null,'127.0.0.1');
if(($secondOrder['discountAmount']??0)!==1000)throw new RuntimeException('Released coupon could not be used by the next eligible order.');
if((int)$pdo->query("SELECT stock FROM products WHERE id='test-product'")->fetchColumn()!==3)throw new RuntimeException('Replacement order did not reserve stock.');
$q=$pdo->query("SELECT used_count FROM discount_coupons WHERE code='TEST-1000'");
if((int)$q->fetchColumn()!==1)throw new RuntimeException('Coupon usage was not reserved for the replacement order.');
$paid=$orders->verifyManualPayment((string)$secondOrder['id'],$ownerId,'127.0.0.1','TEST-REF-1002','manual payment integration test');
if(($paid['paymentStatus']??'')!=='paid'||($paid['status']??'')!=='paid'||(int)($paid['paid_amount_irr']??0)!==1990100)throw new RuntimeException('Manual payment verification failed.');
try{$orders->updateOrderStatus((string)$secondOrder['id'],'cancelled',$ownerId,'127.0.0.1','must not cancel paid order');throw new RuntimeException('Paid order was cancelled without refund handling.');}catch(RuntimeException $e){if((int)$e->getCode()!==409)throw $e;}
$processing=$orders->updateOrderStatus((string)$secondOrder['id'],'processing',$ownerId,'127.0.0.1','payment verified; production may start');
if(($processing['status']??'')!=='processing')throw new RuntimeException('Paid order status transition failed.');
$q=$pdo->prepare('SELECT inventory_state FROM order_items WHERE order_id=?');$q->execute([(string)$secondOrder['id']]);if($q->fetchColumn()!=='committed')throw new RuntimeException('Reserved inventory was not committed after payment verification.');
$third=$payload;$third['idempotencyKey']='integration-test-order-key-0004';$third['customer']['phone']='09123456782';$third['couponCodes']=[];$thirdOrder=$orders->createCheckoutOrder($third,null,'127.0.0.1');
if((int)$pdo->query("SELECT stock FROM products WHERE id='test-product'")->fetchColumn()!==1)throw new RuntimeException('Third order did not reserve remaining stock.');

$registry=new PaymentGatewayRegistry(false);
$testAdapter=new TestPaymentAdapter();
$registry->register($testAdapter);
$paymentService=new PaymentService($pdo,$registry,new CredentialVault(base64_encode(random_bytes(32))),'https://example.com');
$testGateway=$paymentService->createGateway([
 'providerKey'=>'test_payment','displayName'=>'CI payment adapter','environment'=>'sandbox',
 'isEnabled'=>true,'isDefault'=>false,'credentials'=>['api_key'=>'test']
],$ownerId,'127.0.0.1');
$paymentOrderPayload=$payload;
$paymentOrderPayload['idempotencyKey']='integration-test-payment-order-key-0001';
$paymentOrderPayload['paymentMethod']='gateway:'.(int)$testGateway['id'];
$paymentOrderPayload['couponCodes']=[];
$paymentOrderPayload['customer']['phone']='09123456783';
$paymentOrderPayload['items']=[['productId'=>'test-product','variantKey'=>'test-product|گردویی|استاندارد|','color'=>'گردویی','size'=>'استاندارد','customText'=>'','qty'=>1]];
$paymentOrder=$orders->createCheckoutOrder($paymentOrderPayload,null,'127.0.0.1');
$paymentContext=[
 'orderId'=>(string)$paymentOrder['id'],'amountToman'=>(int)$paymentOrder['total_toman'],
 'customerMobile'=>(string)$paymentOrder['customer_mobile'],'description'=>'CI payment attempt',
 'gatewayId'=>(int)$testGateway['id'],'idempotencyKey'=>$paymentOrderPayload['idempotencyKey'],
 'paymentIdempotencyKey'=>'integration-payment-attempt-0001'
];
$firstAttempt=$paymentService->initiateCheckoutPayment($paymentContext);
if(empty($firstAttempt['ok'])||TestPaymentAdapter::$initiateCalls!==1)throw new RuntimeException('First payment attempt did not reach the test adapter exactly once.');
$secondContext=$paymentContext;$secondContext['paymentIdempotencyKey']='integration-payment-attempt-0002';
$blockedAttempt=$paymentService->initiateCheckoutPayment($secondContext);
if(!empty($blockedAttempt['ok'])||TestPaymentAdapter::$initiateCalls!==1)throw new RuntimeException('A second active payment attempt was not blocked.');
$pdo->prepare("UPDATE payment_transactions SET status='failed' WHERE order_id=?")->execute([(string)$paymentOrder['id']]);
$retryContext=$paymentContext;$retryContext['paymentIdempotencyKey']='integration-payment-attempt-0003';
$retryAttempt=$paymentService->initiateCheckoutPayment($retryContext);
if(empty($retryAttempt['ok'])||TestPaymentAdapter::$initiateCalls!==2)throw new RuntimeException('A new payment attempt after a definitive failure was not allowed.');
$paymentCount=$pdo->prepare('SELECT COUNT(*) FROM payment_transactions WHERE order_id=?');
$paymentCount->execute([(string)$paymentOrder['id']]);
if((int)$paymentCount->fetchColumn()!==2)throw new RuntimeException('Payment attempt history was not persisted correctly.');
try{$orders->verifyManualPayment((string)$thirdOrder['id'],$ownerId,'127.0.0.1','TEST-REF-1002','duplicate reference test');throw new RuntimeException('Duplicate manual payment reference was accepted.');}catch(RuntimeException $e){if((int)$e->getCode()!==409)throw $e;}
$customers=$orders->listCustomers();
if(count($customers['items']??[])!==4)throw new RuntimeException('Customer records were not persisted.');
if(!AuthMiddleware::roleCan('owner','payments.verify_manual')||AuthMiddleware::roleCan('order_manager','payments.verify_manual')||AuthMiddleware::roleCan('customer_support','orders.update_status'))throw new RuntimeException('Order/payment RBAC policy test failed.');
echo "Order, payment attempt idempotency, retry safety, discount cap, manual payment, status transition, customer persistence and RBAC tests passed.\\n";
