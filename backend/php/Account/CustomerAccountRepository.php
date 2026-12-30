<?php
declare(strict_types=1);

namespace Denavand\Account;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class CustomerAccountRepository
{
    public function __construct(private PDO $pdo) {}

    public function getProfile(int $userId): array
    {
        $q=$this->pdo->prepare('SELECT u.id,u.mobile,u.display_name,c.email FROM users u LEFT JOIN customers c ON c.user_id=u.id WHERE u.id=? AND u.role=\'customer\' AND u.is_active=1 LIMIT 1');
        $q->execute([$userId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new RuntimeException('حساب مشتری یافت نشد.',404);
        return ['id'=>(string)$row['id'],'mobile'=>(string)$row['mobile'],'name'=>(string)($row['display_name']??''),'email'=>(string)($row['email']??''),'addresses'=>$this->listAddresses($userId)];
    }

    public function updateProfile(int $userId,array $input): array
    {
        $name=$this->text($input['name']??'',120,true);if(mb_strlen($name)<3)throw new InvalidArgumentException('نام و نام خانوادگی معتبر نیست.');
        $email=$this->text($input['email']??'',191);if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('ایمیل معتبر نیست.');
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare("UPDATE users SET display_name=? WHERE id=? AND role='customer' AND is_active=1");$q->execute([$name,$userId]);
            if($q->rowCount()===0){$q=$this->pdo->prepare("SELECT id FROM users WHERE id=? AND role='customer' AND is_active=1");$q->execute([$userId]);if(!$q->fetchColumn())throw new RuntimeException('حساب مشتری یافت نشد.',404);}
            $u=$this->pdo->prepare('SELECT mobile FROM users WHERE id=?');$u->execute([$userId]);$mobile=(string)$u->fetchColumn();
            $q=$this->pdo->prepare('INSERT INTO customers(user_id,mobile,display_name,email) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),email=VALUES(email)');
            $q->execute([$userId,$mobile,$name,$email!==''?$email:null]);
            $this->pdo->commit();return $this->getProfile($userId);
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function listAddresses(int $userId): array
    {
        $q=$this->pdo->prepare('SELECT id,title,province,city,address,postal_code,is_default,created_at,updated_at FROM customer_addresses WHERE user_id=? ORDER BY is_default DESC,id DESC');$q->execute([$userId]);
        return array_map(static fn($r)=>['id'=>(string)$r['id'],'title'=>$r['title'],'province'=>$r['province'],'city'=>$r['city'],'address'=>$r['address'],'postalCode'=>$r['postal_code'],'isDefault'=>(bool)$r['is_default'],'createdAt'=>$r['created_at']],$q->fetchAll(PDO::FETCH_ASSOC));
    }

    public function saveAddress(int $userId,array $input,?int $addressId=null): array
    {
        $title=$this->text($input['title']??'نشانی منزل',80,true);
        $province=$this->text($input['province']??'',100,true);$city=$this->text($input['city']??'',100,true);
        $address=$this->text($input['address']??'',1000,true);if(mb_strlen($address)<10)throw new InvalidArgumentException('نشانی کامل‌تری وارد کنید.');
        $postal=preg_replace('/\D/','',(string)($input['postalCode']??''))??'';if(!preg_match('/^[0-9]{10}$/',$postal))throw new InvalidArgumentException('کد پستی باید ده رقم باشد.');
        $makeDefault=!empty($input['isDefault']);
        $this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->prepare("SELECT id FROM users WHERE id=? AND role='customer' AND is_active=1 FOR UPDATE");$lock->execute([$userId]);if(!$lock->fetchColumn())throw new RuntimeException('حساب مشتری یافت نشد.',404);
            if($addressId!==null){$check=$this->pdo->prepare('SELECT id FROM customer_addresses WHERE id=? AND user_id=? FOR UPDATE');$check->execute([$addressId,$userId]);if(!$check->fetchColumn())throw new RuntimeException('نشانی موردنظر یافت نشد.',404);}
            $count=$this->pdo->prepare('SELECT COUNT(*) FROM customer_addresses WHERE user_id=?');$count->execute([$userId]);$isFirst=(int)$count->fetchColumn()===0;
            if($makeDefault||$isFirst)$this->pdo->prepare('UPDATE customer_addresses SET is_default=0 WHERE user_id=?')->execute([$userId]);
            if($addressId===null){
                $q=$this->pdo->prepare('INSERT INTO customer_addresses(user_id,title,province,city,address,postal_code,is_default) VALUES(?,?,?,?,?,?,?)');$q->execute([$userId,$title,$province,$city,$address,$postal,($makeDefault||$isFirst)?1:0]);$addressId=(int)$this->pdo->lastInsertId();
            }else{
                $q=$this->pdo->prepare('UPDATE customer_addresses SET title=?,province=?,city=?,address=?,postal_code=?,is_default=? WHERE id=? AND user_id=?');$q->execute([$title,$province,$city,$address,$postal,($makeDefault||$isFirst)?1:0,$addressId,$userId]);
            }
            $this->pdo->commit();foreach($this->listAddresses($userId) as $row)if((int)$row['id']===$addressId)return $row;throw new RuntimeException('ذخیره نشانی انجام شد اما بازیابی آن ناموفق بود.',500);
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function deleteAddress(int $userId,int $addressId): void
    {
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT is_default FROM customer_addresses WHERE id=? AND user_id=? FOR UPDATE');$q->execute([$addressId,$userId]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)throw new RuntimeException('نشانی موردنظر یافت نشد.',404);
            $this->pdo->prepare('DELETE FROM customer_addresses WHERE id=? AND user_id=?')->execute([$addressId,$userId]);
            if((int)$row['is_default']===1){$next=$this->pdo->prepare('SELECT id FROM customer_addresses WHERE user_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');$next->execute([$userId]);$id=$next->fetchColumn();if($id)$this->pdo->prepare('UPDATE customer_addresses SET is_default=1 WHERE id=? AND user_id=?')->execute([(int)$id,$userId]);}
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function text(mixed $v,int $max,bool $required=false): string
    {
        if(!is_scalar($v))throw new InvalidArgumentException('مقدار متنی معتبر نیست.');$s=trim((string)$v);
        if($required&&$s==='')throw new InvalidArgumentException('تکمیل فیلدهای الزامی ضروری است.');
        if(mb_strlen($s)>$max)throw new InvalidArgumentException('طول فیلد بیش از حد مجاز است.');return $s;
    }
}
