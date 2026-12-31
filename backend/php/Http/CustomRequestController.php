<?php
declare(strict_types=1);

namespace Denavand\Http;

use Denavand\Auth\AuthMiddleware;
use Denavand\Requests\CustomRequestRepository;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class CustomRequestController
{
    public function __construct(private CustomRequestRepository $requests,private AuthMiddleware $auth) {}

    public function create(): void
    {
        $this->auth->verifySameOrigin();
        try{
            $body=$this->body();
            $user=$this->auth->optionalUser();
            $customerId=$user&&($user['role']??'')==='customer'?(int)$user['id']:null;
            $ip=$_SERVER['REMOTE_ADDR']??null;
            $created=$this->requests->create($body,$customerId,is_string($ip)?$ip:null);
            Router::json(201,['ok'=>true,'request'=>$created]);
        }catch(Throwable $e){$this->fail($e);}
    }

    public function adminList(): void
    {
        $this->auth->requireAdminPermission('support.manage');
        $limit=isset($_GET['limit'])?(int)$_GET['limit']:50;
        $offset=isset($_GET['offset'])?(int)$_GET['offset']:0;
        $status=isset($_GET['status'])?trim((string)$_GET['status']):null;
        Router::json(200,['ok'=>true,'requests'=>$this->requests->list($limit,$offset,$status)]);
    }

    public function adminUpdateStatus(int $id): void
    {
        $this->auth->verifySameOrigin();
        $this->auth->requireAdminPermission('support.manage');
        try{
            $body=$this->body();
            $status=trim((string)($body['status']??''));
            if(!$this->requests->updateStatus($id,$status))throw new RuntimeException('درخواست موردنظر یافت نشد.',404);
            Router::json(200,['ok'=>true,'id'=>$id,'status'=>$status]);
        }catch(Throwable $e){$this->fail($e);}
    }

    public function adminDelete(int $id): void
    {
        $this->auth->verifySameOrigin();
        $this->auth->requireAdminPermission('support.manage');
        if(!$this->requests->delete($id))Router::json(404,['ok'=>false,'code'=>'REQUEST_NOT_FOUND','message'=>'درخواست موردنظر یافت نشد.']);
        else Router::json(200,['ok'=>true,'id'=>$id]);
    }

    private function body(): array
    {
        $raw=file_get_contents('php://input');
        if(!is_string($raw)||strlen($raw)>16384)throw new InvalidArgumentException('درخواست خالی یا بیش از حد بزرگ است.');
        $body=json_decode($raw,true);
        if(!is_array($body))throw new InvalidArgumentException('بدنه درخواست باید JSON معتبر باشد.');
        return $body;
    }

    private function fail(Throwable $e): void
    {
        $code=(int)$e->getCode();
        if($e instanceof InvalidArgumentException)$code=422;
        if(!in_array($code,[400,401,403,404,409,422,429,503],true))$code=500;
        Router::json($code,['ok'=>false,'code'=>'CUSTOM_REQUEST_FAILED','message'=>$code>=500?'خطای داخلی ثبت درخواست.':$e->getMessage()]);
    }
}
