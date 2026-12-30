<?php
declare(strict_types=1);

namespace Denavand\Http;

use Denavand\Account\CustomerAccountRepository;
use Denavand\Auth\AuthMiddleware;
use InvalidArgumentException;
use Throwable;

final class CustomerAccountController
{
    public function __construct(private CustomerAccountRepository $accounts,private AuthMiddleware $auth){}

    public function profile(): void
    {
        try{$user=$this->auth->requireCustomerSession();Router::json(200,['ok'=>true,'profile'=>$this->accounts->getProfile((int)$user['id'])]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function updateProfile(): void
    {
        $this->auth->verifySameOrigin();
        try{$user=$this->auth->requireCustomerSession();Router::json(200,['ok'=>true,'profile'=>$this->accounts->updateProfile((int)$user['id'],$this->body())]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function addresses(): void
    {
        try{$user=$this->auth->requireCustomerSession();Router::json(200,['ok'=>true,'addresses'=>$this->accounts->listAddresses((int)$user['id'])]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function createAddress(): void
    {
        $this->auth->verifySameOrigin();
        try{$user=$this->auth->requireCustomerSession();$row=$this->accounts->saveAddress((int)$user['id'],$this->body());Router::json(201,['ok'=>true,'address'=>$row]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function updateAddress(string $id): void
    {
        $this->auth->verifySameOrigin();
        try{$user=$this->auth->requireCustomerSession();$row=$this->accounts->saveAddress((int)$user['id'],$this->body(),$this->positiveId($id));Router::json(200,['ok'=>true,'address'=>$row]);}
        catch(Throwable $e){$this->fail($e);}
    }

    public function deleteAddress(string $id): void
    {
        $this->auth->verifySameOrigin();
        try{$user=$this->auth->requireCustomerSession();$this->accounts->deleteAddress((int)$user['id'],$this->positiveId($id));Router::json(200,['ok'=>true]);}
        catch(Throwable $e){$this->fail($e);}
    }

    private function body(): array
    {
        $raw=file_get_contents('php://input');if(!is_string($raw)||strlen($raw)>16384)throw new InvalidArgumentException('درخواست خالی یا بیش از حد بزرگ است.');
        $data=json_decode($raw,true);if(!is_array($data))throw new InvalidArgumentException('بدنه درخواست باید JSON معتبر باشد.');return $data;
    }

    private function positiveId(string $id): int
    {
        if(!preg_match('/^[1-9][0-9]{0,17}$/',$id))throw new InvalidArgumentException('شناسه نشانی معتبر نیست.');return (int)$id;
    }

    private function fail(Throwable $e): void
    {
        $code=(int)$e->getCode();if($e instanceof InvalidArgumentException)$code=422;
        if(!in_array($code,[400,401,403,404,409,422],true))$code=500;
        Router::json($code,['ok'=>false,'code'=>'ACCOUNT_REQUEST_FAILED','message'=>$code>=500?'خطای داخلی حساب کاربری.':$e->getMessage()]);
    }
}
