<?php
declare(strict_types=1);

namespace Denavand\Requests;

use Denavand\Auth\AuthService;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class CustomRequestRepository
{
    private const STATUSES=['new','contacted','quoted','accepted','rejected','completed'];

    public function __construct(private PDO $pdo,private string $rateLimitSecret) {}

    public function create(array $input,?int $customerUserId,?string $ip): array
    {
        $sourceType=($input['sourceType']??'customization')==='bulk'?'bulk':'customization';
        $productId=trim((string)($input['productId']??''));
        $details=trim((string)($input['details']??''));
        $name=trim((string)($input['customerName']??'مشتری مهمان'));
        $phone=AuthService::normalizeMobile((string)($input['customerPhone']??''));
        $note=trim((string)($input['note']??''));
        $quantity=isset($input['quantity'])?(int)$input['quantity']:null;

        if($productId===''||strlen($productId)>64)throw new InvalidArgumentException('محصول انتخاب‌شده معتبر نیست.');
        if(mb_strlen($details)<10||mb_strlen($details)>5000)throw new InvalidArgumentException('توضیحات درخواست باید بین ۱۰ تا ۵۰۰۰ نویسه باشد.');
        if($name===''||mb_strlen($name)>120)throw new InvalidArgumentException('نام مشتری معتبر نیست.');
        if(mb_strlen($note)>1000)throw new InvalidArgumentException('یادداشت تکمیلی بیش از حد طولانی است.');
        if($sourceType==='bulk'&&($quantity===null||$quantity<2||$quantity>100000))throw new InvalidArgumentException('تعداد سفارش عمده باید بین ۲ تا ۱۰۰۰۰۰ باشد.');
        if($sourceType!=='bulk')$quantity=null;

        $ipValue=is_string($ip)&&filter_var($ip,FILTER_VALIDATE_IP)?$ip:'unknown';
        $buckets=[
            ['key'=>'mobile:'.$phone,'limit'=>3],
            ['key'=>'ip:'.$ipValue,'limit'=>10],
        ];

        $this->pdo->beginTransaction();
        try{
            $this->pdo->exec('DELETE FROM custom_request_rate_limits WHERE window_started_at < DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY)');
            $upsert=$this->pdo->prepare(
                'INSERT INTO custom_request_rate_limits(bucket_hash,window_started_at,hit_count)
                 VALUES(?,UTC_TIMESTAMP(),1)
                 ON DUPLICATE KEY UPDATE
                   hit_count=IF(window_started_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),1,hit_count+1),
                   window_started_at=IF(window_started_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR),UTC_TIMESTAMP(),window_started_at)'
            );
            $read=$this->pdo->prepare('SELECT hit_count FROM custom_request_rate_limits WHERE bucket_hash=?');
            foreach($buckets as $bucket){
                $hash=hash_hmac('sha256',$bucket['key'],$this->rateLimitSecret);
                $upsert->execute([$hash]);
                $read->execute([$hash]);
                if((int)$read->fetchColumn()>(int)$bucket['limit']){
                    $this->pdo->commit();
                    throw new RuntimeException('تعداد درخواست‌های ثبت‌شده بیش از حد مجاز است؛ یک ساعت دیگر تلاش کنید.',429);
                }
            }

            $productStmt=$this->pdo->prepare('SELECT id,title,code FROM products WHERE id=? AND is_active=1 AND deleted_at IS NULL LIMIT 1');
            $productStmt->execute([$productId]);
            $product=$productStmt->fetch(PDO::FETCH_ASSOC);
            if(!$product)throw new RuntimeException('محصول انتخاب‌شده دیگر در دسترس نیست.',404);

            $requestCode=($sourceType==='bulk'?'BLK-':'CST-').strtoupper(bin2hex(random_bytes(6)));
            $stmt=$this->pdo->prepare(
                'INSERT INTO custom_requests
                 (request_code,source_type,product_id,product_title_snapshot,product_code_snapshot,customer_user_id,customer_name,customer_phone,details,quantity,note)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?)'
            );
            $stmt->execute([
                $requestCode,$sourceType,(string)$product['id'],(string)$product['title'],(string)$product['code'],
                $customerUserId,$name,$phone,$details,$quantity,$note
            ]);
            $id=(int)$this->pdo->lastInsertId();
            $this->pdo->commit();
            return [
                'id'=>(string)$id,'code'=>$requestCode,'sourceType'=>$sourceType,'productId'=>(string)$product['id'],
                'productTitle'=>(string)$product['title'],'productCode'=>(string)$product['code'],
                'customerName'=>$name,'customerPhone'=>$phone,'details'=>$details,'quantity'=>$quantity,
                'note'=>$note,'status'=>'new','createdAt'=>gmdate('c')
            ];
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }

    public function list(int $limit=50,int $offset=0,?string $status=null): array
    {
        $limit=max(1,min(100,$limit));$offset=max(0,$offset);
        $where='deleted_at IS NULL';$params=[];
        if($status!==null&&in_array($status,self::STATUSES,true)){$where.=' AND status=?';$params[]=$status;}
        $stmt=$this->pdo->prepare(
            'SELECT id,request_code,source_type,product_id,product_title_snapshot,product_code_snapshot,customer_name,customer_phone,details,quantity,note,status,created_at,updated_at
             FROM custom_requests WHERE '.$where.' ORDER BY created_at DESC,id DESC LIMIT '.$limit.' OFFSET '.$offset
        );
        $stmt->execute($params);
        $items=[];
        foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row){
            $items[]=[
                'id'=>(string)$row['id'],'code'=>(string)$row['request_code'],'sourceType'=>(string)$row['source_type'],
                'productId'=>(string)$row['product_id'],'productTitle'=>(string)$row['product_title_snapshot'],
                'productCode'=>(string)$row['product_code_snapshot'],'customerName'=>(string)$row['customer_name'],
                'customerPhone'=>(string)$row['customer_phone'],'details'=>(string)$row['details'],
                'quantity'=>$row['quantity']===null?null:(int)$row['quantity'],'note'=>(string)$row['note'],
                'status'=>(string)$row['status'],'createdAt'=>(string)$row['created_at'],'updatedAt'=>(string)$row['updated_at']
            ];
        }
        return ['items'=>$items,'limit'=>$limit,'offset'=>$offset];
    }

    public function updateStatus(int $id,string $status): bool
    {
        if(!in_array($status,self::STATUSES,true))throw new InvalidArgumentException('وضعیت درخواست معتبر نیست.');
        $stmt=$this->pdo->prepare('UPDATE custom_requests SET status=? WHERE id=? AND deleted_at IS NULL');
        $stmt->execute([$status,$id]);
        return $stmt->rowCount()===1;
    }

    public function delete(int $id): bool
    {
        $stmt=$this->pdo->prepare('UPDATE custom_requests SET deleted_at=UTC_TIMESTAMP() WHERE id=? AND deleted_at IS NULL');
        $stmt->execute([$id]);
        return $stmt->rowCount()===1;
    }
}
