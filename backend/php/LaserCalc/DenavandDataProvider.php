<?php
declare(strict_types=1);

namespace Denavand\LaserCalc;

use InvalidArgumentException;
use PDO;

final class DenavandDataProvider
{
    public function __construct(private PDO $pdo) {}

    public function products(?string $cursor,int $limit): array
    {
        $cursorData=$this->decodeCursor($cursor);$limit=max(1,min(100,$limit));
        $where='1=1';$params=[];
        if($cursorData){$where.=' AND (p.updated_at>? OR (p.updated_at=? AND p.id>?))';$params=[$cursorData['updatedAt'],$cursorData['updatedAt'],$cursorData['id']];}
        $q=$this->pdo->prepare("SELECT p.id,p.code,p.title,p.category_id,c.name category_name,p.material,p.material_label,p.product_type,p.stock,p.is_available,p.ready_to_ship,p.shipping_days,p.dimensions,p.weight,p.version,p.is_active,p.deleted_at,p.updated_at FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE $where ORDER BY p.updated_at ASC,p.id ASC LIMIT ?");
        foreach($params as $i=>$v)$q->bindValue($i+1,$v);$q->bindValue(count($params)+1,$limit+1,PDO::PARAM_INT);$q->execute();$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $hasMore=count($rows)>$limit;if($hasMore)array_pop($rows);
        $items=array_map(static fn($r)=>[
            'id'=>(string)$r['id'],'code'=>(string)$r['code'],'title'=>(string)$r['title'],
            'categoryId'=>(string)$r['category_id'],'category'=>(string)$r['category_name'],
            'material'=>$r['material'],'materialLabel'=>$r['material_label'],'productType'=>$r['product_type'],
            'stock'=>(int)$r['stock'],'isAvailable'=>(bool)$r['is_available'],'isActive'=>(bool)$r['is_active'],'deletedAt'=>$r['deleted_at'],'readyToShip'=>(bool)$r['ready_to_ship'],
            'shippingDays'=>(int)$r['shipping_days'],'dimensions'=>$r['dimensions'],'weight'=>$r['weight'],
            'version'=>(int)$r['version'],'updatedAt'=>$r['updated_at'],
        ],$rows);
        return ['items'=>$items,'nextCursor'=>$hasMore&&$rows?$this->encodeCursor((string)end($rows)['updated_at'],(string)end($rows)['id']):null];
    }

    public function orders(?string $cursor,int $limit): array
    {
        $cursorData=$this->decodeCursor($cursor);$limit=max(1,min(100,$limit));
        $where="o.payment_status='paid' AND o.status IN ('paid','processing','ready_to_ship','shipped','delivered')";$params=[];
        if($cursorData){$where.=' AND (o.updated_at>? OR (o.updated_at=? AND o.id>?))';$params=[$cursorData['updatedAt'],$cursorData['updatedAt'],$cursorData['id']];}
        $q=$this->pdo->prepare("SELECT o.id,o.customer_id,o.customer_name,o.customer_mobile,o.city,o.province,o.status,o.customer_note,o.created_at,o.updated_at FROM orders o WHERE $where ORDER BY o.updated_at ASC,o.id ASC LIMIT ?");
        foreach($params as $i=>$v)$q->bindValue($i+1,$v);$q->bindValue(count($params)+1,$limit+1,PDO::PARAM_INT);$q->execute();$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $hasMore=count($rows)>$limit;if($hasMore)array_pop($rows);
        $items=[];
        foreach($rows as $row){
            $iq=$this->pdo->prepare('SELECT product_id,product_code,product_title,variant_json,quantity,product_snapshot FROM order_items WHERE order_id=? ORDER BY id');$iq->execute([(string)$row['id']]);
            $orderItems=array_map(static function($item){$variant=json_decode((string)$item['variant_json'],true)?:[];return ['productId'=>(string)$item['product_id'],'productCode'=>(string)$item['product_code'],'title'=>(string)$item['product_title'],'quantity'=>(int)$item['quantity'],'variant'=>['color'=>$variant['color']??null,'size'=>$variant['size']??null,'customText'=>$variant['customText']??null]];},$iq->fetchAll(PDO::FETCH_ASSOC));
            $items[]=[
                'id'=>(string)$row['id'],'customer'=>['id'=>(string)$row['customer_id'],'fullName'=>(string)$row['customer_name'],'phone'=>(string)$row['customer_mobile'],'city'=>(string)$row['city'],'province'=>(string)$row['province']],
                'status'=>(string)$row['status'],'items'=>$orderItems,'note'=>(string)($row['customer_note']??''),'createdAt'=>$row['created_at'],'updatedAt'=>$row['updated_at'],
            ];
        }
        return ['items'=>$items,'nextCursor'=>$hasMore&&$rows?$this->encodeCursor((string)end($rows)['updated_at'],(string)end($rows)['id']):null];
    }

    public function customers(?string $cursor,int $limit): array
    {
        $cursorData=$this->decodeCursor($cursor);$limit=max(1,min(100,$limit));
        $where='1=1';$params=[];
        if($cursorData){$where.=' AND (c.updated_at>? OR (c.updated_at=? AND c.id>?))';$params=[$cursorData['updatedAt'],$cursorData['updatedAt'],$cursorData['id']];}
        $q=$this->pdo->prepare("SELECT c.id,c.display_name,c.mobile,c.city,c.province,c.updated_at FROM customers c WHERE $where ORDER BY c.updated_at ASC,c.id ASC LIMIT ?");
        foreach($params as $i=>$v)$q->bindValue($i+1,$v);$q->bindValue(count($params)+1,$limit+1,PDO::PARAM_INT);$q->execute();$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $hasMore=count($rows)>$limit;if($hasMore)array_pop($rows);
        $items=array_map(static fn($r)=>['id'=>(string)$r['id'],'fullName'=>(string)$r['display_name'],'phone'=>(string)$r['mobile'],'city'=>(string)($r['city']??''),'province'=>(string)($r['province']??''),'updatedAt'=>$r['updated_at']],$rows);
        return ['items'=>$items,'nextCursor'=>$hasMore&&$rows?$this->encodeCursor((string)end($rows)['updated_at'],(string)end($rows)['id']):null];
    }

    public function salesSummary(): array
    {
        $q=$this->pdo->query("SELECT COUNT(*) paid_orders,COALESCE(SUM(total_toman),0) revenue FROM orders WHERE payment_status='paid'");
        $row=$q?$q->fetch(PDO::FETCH_ASSOC):[];
        return ['confirmedRevenueToman'=>(int)($row['revenue']??0),'paidOrderCount'=>(int)($row['paid_orders']??0),'currency'=>'TOMAN','source'=>'DENAVAND verified orders'];
    }

    private function encodeCursor(string $updatedAt,string $id): string
    {
        return rtrim(strtr(base64_encode(json_encode(['updatedAt'=>$updatedAt,'id'=>$id],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),'+/','-_'),'=');
    }

    private function decodeCursor(?string $cursor): ?array
    {
        if($cursor===null||$cursor==='')return null;
        if(strlen($cursor)>512)throw new InvalidArgumentException('همگام‌ساز نشانگر صفحه‌بندی معتبر نیست.');
        $raw=base64_decode(strtr($cursor,'-_','+/'),true);$data=is_string($raw)?json_decode($raw,true):null;
        if(!is_array($data)||!is_string($data['updatedAt']??null)||!is_string($data['id']??null)||!preg_match('/^[A-Za-z0-9_:-]{1,64}$/',$data['id']))throw new InvalidArgumentException('همگام‌ساز نشانگر صفحه‌بندی معتبر نیست.');
        return ['updatedAt'=>$data['updatedAt'],'id'=>$data['id']];
    }
}
