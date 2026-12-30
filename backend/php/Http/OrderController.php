<?php
declare(strict_types=1);
namespace Denavand\Http;

use Denavand\Auth\AuthMiddleware;
use Denavand\Orders\DiscountService;
use Denavand\Orders\OrderRepository;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class OrderController
{
    public function __construct(private OrderRepository $orders,private DiscountService $discounts,private AuthMiddleware $auth){}

    public function checkout(): void
    {
        $this->auth->verifySameOrigin();
        try{
            $user=$this->auth->optionalUser();
            if($user&&($user['role']??'')!=='customer')throw new RuntimeException('حساب مدیر برای ثبت سفارش مشتری قابل استفاده نیست.',403);
            $result=$this->orders->createCheckoutOrder($this->body(),$user,$this->clientIp());
            Router::json(201,['ok'=>true,'order'=>$result]);
        }catch(Throwable $e){$this->fail($e);}
    }

    public function customerOrders(): void
    {
        try{$user=$this->auth->requireCustomerSession();$result=$this->orders->listCustomerOrders((int)$user['id'],(int)($_GET['limit']??30),(int)($_GET['offset']??0));Router::json(200,['ok'=>true]+$result);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function adminOrders(): void
    {
        $this->auth->requireAdminPermission('orders.read');
        try{Router::json(200,['ok'=>true]+$this->orders->listAdminOrders(['q'=>(string)($_GET['q']??''),'status'=>(string)($_GET['status']??''),'limit'=>(int)($_GET['limit']??30),'offset'=>(int)($_GET['offset']??0)]));}
        catch(Throwable $e){$this->fail($e);}
    }

    public function adminOrder(string $id): void
    {
        $this->auth->requireAdminPermission('orders.read');
        $order=$this->orders->getOrder($id);
        if(!$order){Router::json(404,['ok'=>false,'message'=>'سفارش یافت نشد.']);return;}
        Router::json(200,['ok'=>true,'order'=>$order]);
    }

    public function adminUpdateStatus(string $id): void
    {
        $this->auth->verifySameOrigin();$actor=$this->auth->requireAdminPermission('orders.update_status');
        try{$body=$this->body();$order=$this->orders->updateOrderStatus($id,(string)($body['status']??''),(int)$actor['userId'],$actor['ip']??null,(string)($body['note']??''));Router::json(200,['ok'=>true,'order'=>$order]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function adminVerifyManualPayment(string $id): void
    {
        $this->auth->verifySameOrigin();$actor=$this->auth->requireAdminPermission('payments.verify_manual');
        try{$body=$this->body();$order=$this->orders->verifyManualPayment($id,(int)$actor['userId'],$actor['ip']??null,(string)($body['referenceId']??''),(string)($body['note']??''));Router::json(200,['ok'=>true,'order'=>$order]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function adminCustomers(): void
    {
        $this->auth->requireAdminPermission('customers.read');
        try{Router::json(200,['ok'=>true]+$this->orders->listCustomers(['limit'=>(int)($_GET['limit']??50),'offset'=>(int)($_GET['offset']??0)]));}
        catch(Throwable $e){$this->fail($e);}
    }

    public function adminCheckoutSettings(): void
    {
        $this->auth->requireAdminPermission('checkout.settings.manage');
        Router::json(200,['ok'=>true,'settings'=>$this->orders->getCheckoutSettings()]);
    }

    public function publicCheckoutSettings(): void
    {
        Router::json(200,['ok'=>true,'settings'=>$this->orders->getPublicCheckoutSettings()]);
    }

    public function adminSaveCheckoutSettings(): void
    {
        $this->auth->verifySameOrigin();$actor=$this->auth->requireAdminPermission('checkout.settings.manage');
        try{Router::json(200,['ok'=>true,'settings'=>$this->orders->saveCheckoutSettings($this->body(),(int)$actor['userId'])]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function adminDiscountCampaigns(): void
    {
        $this->auth->requireAdminPermission('discounts.manage');
        Router::json(200,['ok'=>true,'campaigns'=>$this->discounts->listCampaigns()]);
    }

    public function adminSaveDiscountCampaign(): void
    {
        $this->auth->verifySameOrigin();$actor=$this->auth->requireAdminPermission('discounts.manage');
        try{Router::json(200,['ok'=>true,'campaign'=>$this->discounts->saveCampaign($this->body(),(int)$actor['userId'])]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function adminUpdateDiscountCampaign(string $id): void
    {
        $this->auth->verifySameOrigin();$actor=$this->auth->requireAdminPermission('discounts.manage');
        try{$body=$this->body();$body['id']=$id;Router::json(200,['ok'=>true,'campaign'=>$this->discounts->saveCampaign($body,(int)$actor['userId'])]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function adminDeleteDiscountCampaign(string $id): void
    {
        $this->auth->verifySameOrigin();$this->auth->requireAdminPermission('discounts.manage');
        try{$this->discounts->deleteCampaign($id);Router::json(200,['ok'=>true]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function adminDiscountSettings(): void
    {
        $this->auth->requireAdminPermission('discounts.manage');
        Router::json(200,['ok'=>true,'settings'=>$this->discounts->getSettings()]);
    }

    public function adminSaveDiscountSettings(): void
    {
        $this->auth->verifySameOrigin();$actor=$this->auth->requireAdminPermission('discounts.manage');
        try{Router::json(200,['ok'=>true,'settings'=>$this->discounts->saveSettings($this->body(),(int)$actor['userId'])]);}
        catch(Throwable $e){$this->fail($e);}
    }

    private function body(): array
    {
        $raw=file_get_contents('php://input');
        if(!is_string($raw)||strlen($raw)>65536)throw new InvalidArgumentException('درخواست خالی یا بیش از حد بزرگ است.');
        $value=json_decode($raw,true);
        if(!is_array($value))throw new InvalidArgumentException('بدنه درخواست باید JSON معتبر باشد.');
        return $value;
    }

    private function clientIp(): ?string
    {
        $ip=$_SERVER['REMOTE_ADDR']??null;
        return is_string($ip)&&filter_var($ip,FILTER_VALIDATE_IP)?$ip:null;
    }

    private function fail(Throwable $e): void
    {
        $code=(int)$e->getCode();
        if($e instanceof InvalidArgumentException)$code=422;
        if(!in_array($code,[400,401,403,404,409,422,429,503],true))$code=500;
        $message=$code>=500?'خطای داخلی سرویس سفارش‌ها.':$e->getMessage();
        Router::json($code,['ok'=>false,'code'=>'ORDER_REQUEST_FAILED','message'=>$message]);
    }
}
