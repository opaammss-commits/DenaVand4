<?php
declare(strict_types=1);
namespace Denavand\Orders;

use PDO;
use PDOException;
use RuntimeException;
use InvalidArgumentException;
use Throwable;

final class OrderRepository
{
    public function __construct(private PDO $pdo,private DiscountService $discounts){}

    public function getCheckoutSettings(): array
    {
        $r=$this->pdo->query('SELECT * FROM checkout_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        return ['isConfigured'=>(bool)($r['is_configured']??false),'shippingCost'=>isset($r['shipping_cost_toman'])?(int)$r['shipping_cost_toman']:null,'freeShippingThreshold'=>isset($r['free_shipping_threshold_toman'])?(int)$r['free_shipping_threshold_toman']:null,'courierExtra'=>isset($r['courier_extra_toman'])?(int)$r['courier_extra_toman']:null,'allowGuestCheckout'=>(bool)($r['allow_guest_checkout']??true),'manualTransferEnabled'=>(bool)($r['manual_transfer_enabled']??false),'manualTransferInstructions'=>(string)($r['manual_transfer_instructions']??'')];
    }

    public function saveCheckoutSettings(array $input,int $actorId): array
    {
        $shipping=$this->nonNegativeInt($input['shippingCost']??null,'هزینه ارسال');
        $threshold=$this->nonNegativeInt($input['freeShippingThreshold']??null,'حد ارسال رایگان');
        $extra=$this->nonNegativeInt($input['courierExtra']??null,'هزینه اضافه پیک');
        $guest=!empty($input['allowGuestCheckout']);$manual=!empty($input['manualTransferEnabled']);$instructions=$this->text($input['manualTransferInstructions']??'',1000);if($manual&&$instructions==='')throw new InvalidArgumentException('برای فعال‌سازی کارت‌به‌کارت، اطلاعات پرداخت باید ثبت شود.');
        $q=$this->pdo->prepare('INSERT INTO checkout_settings(id,is_configured,shipping_cost_toman,free_shipping_threshold_toman,courier_extra_toman,allow_guest_checkout,manual_transfer_enabled,manual_transfer_instructions,updated_by) VALUES(1,1,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE is_configured=1,shipping_cost_toman=VALUES(shipping_cost_toman),free_shipping_threshold_toman=VALUES(free_shipping_threshold_toman),courier_extra_toman=VALUES(courier_extra_toman),allow_guest_checkout=VALUES(allow_guest_checkout),manual_transfer_enabled=VALUES(manual_transfer_enabled),manual_transfer_instructions=VALUES(manual_transfer_instructions),updated_by=VALUES(updated_by)');
        $q->execute([$shipping,$threshold,$extra,$guest?1:0,$manual?1:0,$instructions,$actorId]);
        return $this->getCheckoutSettings();
    }

    public function createCheckoutOrder(array $input,?array $user,?string $ip): array
    {
        $key=$this->text($input['idempotencyKey']??'',128,true);
        if(!preg_match('/^[A-Za-z0-9._:-]{16,128}$/',$key))throw new InvalidArgumentException('شناسه یکتای سفارش معتبر نیست.');
        $customer=$this->validateCustomer($input['customer']??[]);
        $existing=$this->findByIdempotency($key);if($existing){$this->assertIdempotencyOwner($existing,$customer,$user);return $existing;}
        $this->enforceCheckoutRateLimit($customer['mobile'],$ip);
        $settings=$this->getCheckoutSettings();
        if(!$settings['isConfigured'])throw new RuntimeException('تنظیمات هزینه ارسال فروشگاه هنوز توسط مدیر تکمیل نشده است.',503);
        if(!$user&&!$settings['allowGuestCheckout'])throw new RuntimeException('برای ثبت سفارش ابتدا وارد حساب کاربری شوید.',401);
        $shippingMethod=(string)($input['shippingMethod']??'post');
        if(!in_array($shippingMethod,['post','courier'],true))throw new InvalidArgumentException('روش ارسال معتبر نیست.');
        $paymentMethod=(string)($input['paymentMethod']??'gateway-online');
        if(!preg_match('/^(gateway-online|gateway:[1-9][0-9]*|card-transfer)$/',$paymentMethod))throw new InvalidArgumentException('روش پرداخت معتبر نیست.');
        if($paymentMethod==='card-transfer'&&!$settings['manualTransferEnabled'])throw new RuntimeException('پرداخت کارت‌به‌کارت هنوز توسط مدیر پیکربندی نشده است.',503);
        $rawItems=$input['items']??[];
        if(!is_array($rawItems)||count($rawItems)<1||count($rawItems)>50)throw new InvalidArgumentException('سبد خرید خالی یا بیش از حد بزرگ است.');
        $this->pdo->beginTransaction();
        try{
            $existing=$this->findByIdempotency($key,true);if($existing){$this->assertIdempotencyOwner($existing,$customer,$user);$this->pdo->commit();return $existing;}
            $items=$this->loadAuthoritativeItems($rawItems);
            $customerId=$this->upsertCustomer($customer,$user);
            $customerContext=['id'=>(string)$customerId,'userId'=>$user?(int)$user['id']:null,'email'=>$customer['email'],'mobile'=>$customer['mobile']];
            $discount=$this->discounts->evaluate($items,$this->stringList($input['couponCodes']??[]),$customerContext);
            $shippingCost=$shippingMethod==='courier'
                ? (int)$settings['shippingCost']+(int)$settings['courierExtra']
                : ($discount['finalSubtotal']>=(int)$settings['freeShippingThreshold']?0:(int)$settings['shippingCost']);
            $total=max(0,(int)$discount['finalSubtotal']+$shippingCost);
            $orderId='DNV-'.gmdate('ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
            $gatewayId=null;
            if($paymentMethod==='gateway-online'){$q=$this->pdo->query("SELECT id FROM payment_gateways WHERE is_enabled=1 AND is_default=1 LIMIT 1");$gatewayId=(int)$q->fetchColumn();if($gatewayId<1)throw new RuntimeException('درگاه پرداخت آنلاین آماده استفاده نیست.',503);}
            elseif(str_starts_with($paymentMethod,'gateway:')){$gatewayId=(int)substr($paymentMethod,8);$q=$this->pdo->prepare("SELECT id FROM payment_gateways WHERE id=? AND is_enabled=1 LIMIT 1");$q->execute([$gatewayId]);if(!$q->fetchColumn())throw new RuntimeException('درگاه انتخاب‌شده فعال یا متصل نیست.',409);}
            $q=$this->pdo->prepare("INSERT INTO orders(id,idempotency_key,customer_id,user_id,customer_name,customer_mobile,customer_email,province,city,shipping_address,postal_code,customer_note,shipping_method,shipping_cost_toman,subtotal_toman,discount_toman,total_toman,total_quantity,status,payment_status,payment_method,payment_gateway_id,discount_snapshot) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending_payment','pending',?,?,?)");
            $q->execute([$orderId,$key,$customerId,$user?(int)$user['id']:null,$customer['name'],$customer['mobile'],$customer['email']?:null,$customer['province'],$customer['city'],$customer['address'],$customer['postalCode'],$customer['note']?:null,$shippingMethod,$shippingCost,$discount['rawSubtotal'],$discount['totalDiscount'],$total,$discount['totalQuantity'],$paymentMethod,$gatewayId,json_encode($discount['appliedDiscounts'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
            $insert=$this->pdo->prepare('INSERT INTO order_items(order_id,product_id,product_code,product_title,variant_key,variant_json,quantity,unit_price_toman,line_subtotal_toman,line_discount_toman,line_total_toman,inventory_state,product_snapshot) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $movement=$this->pdo->prepare('INSERT INTO product_inventory_movements(product_id,order_id,order_item_id,movement_type,quantity_delta,actor_user_id,note) VALUES(?,?,?,\'order_reserve\',?,?,?)');
            foreach($discount['lines'] as $line){
                $variant=['color'=>$line['color'],'size'=>$line['size'],'customText'=>$line['customText']];
                $snapshot=['id'=>$line['product']['id'],'code'=>$line['product']['code'],'title'=>$line['product']['title'],'image'=>$line['rawProduct']['image_url']??null,'category'=>$line['product']['category'],'price'=>(int)$line['unitPrice']];
                $insert->execute([$orderId,$line['product']['id'],$line['product']['code'],$line['product']['title'],$line['variantKey'],json_encode($variant,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$line['qty'],$line['unitPrice'],$line['lineSubtotal'],$line['lineDiscount'],max(0,$line['lineSubtotal']-$line['lineDiscount']),$line['inventoryReserved']?'reserved':'none',json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
                if($line['inventoryReserved']){$itemId=(int)$this->pdo->lastInsertId();$stockUpdate=$this->pdo->prepare('UPDATE products SET stock=stock-?,version=version+1 WHERE id=? AND stock>=? AND is_active=1 AND deleted_at IS NULL');$stockUpdate->execute([$line['qty'],$line['product']['id'],$line['qty']]);if($stockUpdate->rowCount()!==1)throw new RuntimeException('موجودی محصول هم‌زمان تغییر کرده است؛ سبد خرید را تازه‌سازی کنید.',409);$movement->execute([$line['product']['id'],$orderId,$itemId,-$line['qty'],$user?(int)$user['id']:null,'رزرو موجودی برای سفارش']);}
            }
            $this->discounts->recordRedemptions($orderId,$customerId,$customer['mobile'],$discount['appliedDiscounts']);
            $q=$this->pdo->prepare("INSERT INTO order_status_history(order_id,old_status,new_status,note,actor_user_id,ip_address) VALUES(?,NULL,'pending_payment','سفارش در انتظار پرداخت ثبت شد.',?,?)");
            $q->execute([$orderId,$user?(int)$user['id']:null,$ip]);
            $q=$this->pdo->prepare('UPDATE customers SET last_order_at=UTC_TIMESTAMP() WHERE id=?');$q->execute([$customerId]);
            $this->pdo->commit();
            return $this->getOrder($orderId)??throw new RuntimeException('سفارش ثبت شد اما بازیابی آن ناموفق بود.',500);
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            if($e instanceof PDOException&&(str_contains($e->getMessage(),'uq_orders_idempotency')||(string)$e->getCode()==='23000')){$existing=$this->findByIdempotency($key);if($existing){$this->assertIdempotencyOwner($existing,$customer,$user);return $existing;}}
            throw $e;
        }
    }

    public function getPublicCheckoutSettings(): array { $s=$this->getCheckoutSettings();if(!$s['isConfigured'])return ['ready'=>false];return ['ready'=>true,'shippingCost'=>$s['shippingCost'],'freeShippingThreshold'=>$s['freeShippingThreshold'],'courierExtra'=>$s['courierExtra'],'manualTransferEnabled'=>$s['manualTransferEnabled'],'manualTransferInstructions'=>$s['manualTransferEnabled']?$s['manualTransferInstructions']:'']; }

    public function listAdminOrders(array $filters=[]): array
    {
        $limit=max(1,min(100,(int)($filters['limit']??30)));$offset=max(0,min(1000000,(int)($filters['offset']??0)));
        $where=[];$params=[];
        if(!empty($filters['status'])){$where[]='o.status=?';$params[]=$this->text($filters['status'],32);}
        if(!empty($filters['q'])){$where[]='(o.id LIKE ? OR o.customer_name LIKE ? OR o.customer_mobile LIKE ?)';$v='%'.$this->like((string)$filters['q']).'%';array_push($params,$v,$v,$v);}
        $clause=$where?'WHERE '.implode(' AND ',$where):'';
        $count=$this->pdo->prepare("SELECT COUNT(*) FROM orders o $clause");$count->execute($params);$total=(int)$count->fetchColumn();
        $q=$this->pdo->prepare("SELECT o.id,o.customer_name,o.customer_mobile,o.city,o.total_toman,o.total_quantity,o.status,o.payment_status,o.created_at,c.id customer_id FROM orders o JOIN customers c ON c.id=o.customer_id $clause ORDER BY o.created_at DESC LIMIT ? OFFSET ?");
        foreach($params as $i=>$v)$q->bindValue($i+1,$v);$q->bindValue(count($params)+1,$limit,PDO::PARAM_INT);$q->bindValue(count($params)+2,$offset,PDO::PARAM_INT);$q->execute();
        return ['items'=>array_map([$this,'formatOrderSummary'],$q->fetchAll(PDO::FETCH_ASSOC)),'total'=>$total,'limit'=>$limit,'offset'=>$offset];
    }

    public function getOrder(string $id): ?array
    {
        $q=$this->pdo->prepare('SELECT o.*,c.email customer_record_email FROM orders o JOIN customers c ON c.id=o.customer_id WHERE o.id=? LIMIT 1');$q->execute([$id]);$o=$q->fetch(PDO::FETCH_ASSOC);if(!$o)return null;
        $items=$this->pdo->prepare('SELECT * FROM order_items WHERE order_id=? ORDER BY id');$items->execute([$id]);
        $o['items']=array_map(function($r){$v=json_decode((string)$r['variant_json'],true)?:[];return ['id'=>$r['product_id'],'code'=>$r['product_code'],'title'=>$r['product_title'],'qty'=>(int)$r['quantity'],'price'=>(int)$r['unit_price_toman'],'discount'=>(int)$r['line_discount_toman'],'total'=>(int)$r['line_total_toman'],'color'=>$v['color']??'','size'=>$v['size']??'','customText'=>$v['customText']??''];},$items->fetchAll(PDO::FETCH_ASSOC));
        $o['id']=(string)$o['id'];$o['total']=(int)$o['total_toman'];$o['subtotal']=(int)$o['subtotal_toman'];$o['discountAmount']=(int)$o['discount_toman'];$o['shippingCost']=(int)$o['shipping_cost_toman'];$o['itemsCount']=(int)$o['total_quantity'];$o['statusKey']=$this->statusKey((string)$o['status']);$o['date']=(string)$o['created_at'];$o['paymentStatus']=(string)$o['payment_status'];$o['paymentMethod']=(string)$o['payment_method'];$o['appliedDiscounts']=json_decode((string)$o['discount_snapshot'],true)?:[];
        return $o;
    }

    public function listCustomerOrders(int $userId,int $limit=30,int $offset=0): array
    {
        $q=$this->pdo->prepare('SELECT id FROM orders WHERE user_id=? ORDER BY created_at DESC LIMIT ? OFFSET ?');$q->bindValue(1,$userId,PDO::PARAM_INT);$q->bindValue(2,max(1,min(100,$limit)),PDO::PARAM_INT);$q->bindValue(3,max(0,$offset),PDO::PARAM_INT);$q->execute();
        $out=[];foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id){$o=$this->getOrder((string)$id);if($o)$out[]=$o;}return ['items'=>$out];
    }

    public function updateOrderStatus(string $id,string $next,int $actorId,?string $ip,string $note=''): array
    {
        $allowed=['pending_payment'=>['cancelled'],'paid'=>['processing'],'processing'=>['ready_to_ship'],'ready_to_ship'=>['shipped'],'shipped'=>['delivered'],'delivered'=>[],'cancelled'=>[],'refunded'=>[]];
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT status,payment_status FROM orders WHERE id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new RuntimeException('سفارش یافت نشد.',404);
            $old=(string)$row['status'];if(!in_array($next,$allowed[$old]??[],true))throw new RuntimeException('تغییر وضعیت انتخاب‌شده مجاز نیست.',409);
            if($next==='processing'&&$row['payment_status']!=='paid')throw new RuntimeException('سفارش تا پیش از تأیید پرداخت وارد تولید نمی‌شود.',409);
            if($next==='cancelled'){$this->releaseInventoryReservations($id,$actorId);$this->discounts->releaseRedemptions($id);}
            $q=$this->pdo->prepare('UPDATE orders SET status=? WHERE id=?');$q->execute([$next,$id]);
            $q=$this->pdo->prepare('INSERT INTO order_status_history(order_id,old_status,new_status,note,actor_user_id,ip_address) VALUES(?,?,?,?,?,?)');$q->execute([$id,$old,$next,$this->text($note,500),$actorId,$ip]);
            $this->pdo->commit();return $this->getOrder($id)??[];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function commitInventoryReservations(string $orderId): void { $q=$this->pdo->prepare("UPDATE order_items SET inventory_state='committed' WHERE order_id=? AND inventory_state='reserved'");$q->execute([$orderId]); }

    private function releaseInventoryReservations(string $orderId,int $actorId): void { $q=$this->pdo->prepare("SELECT id,product_id,quantity FROM order_items WHERE order_id=? AND inventory_state='reserved' FOR UPDATE");$q->execute([$orderId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$update=$this->pdo->prepare('UPDATE products SET stock=stock+?,version=version+1 WHERE id=?');$movement=$this->pdo->prepare("INSERT INTO product_inventory_movements(product_id,order_id,order_item_id,movement_type,quantity_delta,actor_user_id,note) VALUES(?,?,?,'order_release',?,?,?)");foreach($rows as $row){$qty=(int)$row['quantity'];$update->execute([$qty,(string)$row['product_id']]);$movement->execute([(string)$row['product_id'],$orderId,(int)$row['id'],$qty,$actorId,'آزادسازی موجودی سفارش لغوشده']);}$q=$this->pdo->prepare("UPDATE order_items SET inventory_state='released' WHERE order_id=? AND inventory_state='reserved'");$q->execute([$orderId]); }

    public function applyLaserCalcProductionStatus(string $orderId,string $next,?int $progress,?string $note,?int $deviceId,?string $ip): bool
    {
        $allowed=['paid'=>['processing'],'processing'=>['ready_to_ship'],'ready_to_ship'=>['shipped']];
        if(!in_array($next,['processing','ready_to_ship','shipped'],true))return false;
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT status,payment_status FROM orders WHERE id=? FOR UPDATE');$q->execute([$orderId]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row||$row['payment_status']!=='paid'||!in_array($next,$allowed[(string)$row['status']]??[],true)){$this->pdo->rollBack();return false;}
            $q=$this->pdo->prepare('UPDATE orders SET status=? WHERE id=?');$q->execute([$next,$orderId]);
            $audit='به‌روزرسانی وضعیت تولید از LaserCalc device #'.(int)$deviceId;
            if($progress!==null)$audit.='؛ پیشرفت '.$progress.'٪';
            if($note!==null&&trim($note)!=='')$audit.='؛ '.mb_substr(trim($note),0,300);
            $q=$this->pdo->prepare('INSERT INTO order_status_history(order_id,old_status,new_status,note,actor_user_id,ip_address) VALUES(?,?,?,?,NULL,?)');$q->execute([$orderId,(string)$row['status'],$next,$this->text($audit,500),$ip]);
            $this->pdo->commit();return true;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function markGatewayPaymentPaid(string $orderId,array $payment): void
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT status,payment_status,payment_method,payment_gateway_id,total_toman FROM orders WHERE id=? FOR UPDATE');$q->execute([$orderId]);$order=$q->fetch(PDO::FETCH_ASSOC);
            if(!$order)throw new RuntimeException('سفارش مربوط به تراکنش درگاه یافت نشد.',404);
            if($order['payment_status']==='paid'||$order['status']!=='pending_payment')throw new RuntimeException('این سفارش قبلاً پرداخت شده یا دیگر در وضعیت قابل پرداخت نیست.',409);
            if($order['status']!=='pending_payment'||$order['payment_status']!=='pending'||!str_starts_with((string)$order['payment_method'],'gateway'))throw new RuntimeException('سفارش در وضعیت قابل پرداخت آنلاین نیست.',409);
            if((int)$order['payment_gateway_id']!==(int)($payment['gatewayId']??0))throw new RuntimeException('درگاه تراکنش با درگاه ثبت‌شده سفارش مطابقت ندارد.',409);
            $expected=(int)$order['total_toman']*10;if($expected<1||$expected!==(int)($payment['amountIrr']??0))throw new RuntimeException('مبلغ تراکنش با مبلغ سفارش مطابقت ندارد.',409);
            $reference=$this->text((string)($payment['referenceId']??''),191,true);if($reference==='')throw new RuntimeException('شماره مرجع پرداخت معتبر نیست.');
            $q=$this->pdo->prepare("UPDATE orders SET payment_status='paid',status='paid',payment_reference_id=?,paid_amount_irr=?,paid_at=UTC_TIMESTAMP() WHERE id=? AND payment_status='pending'");$q->execute([$reference,$expected,$orderId]);
            if($q->rowCount()!==1)throw new RuntimeException('وضعیت پرداخت سفارش هم‌زمان تغییر کرده است.',409);
            $q=$this->pdo->prepare("INSERT INTO order_status_history(order_id,old_status,new_status,note,actor_user_id,ip_address) VALUES(?,'pending_payment','paid',?,NULL,NULL)");$q->execute([$orderId,'تأیید سروربه‌سرور درگاه؛ تراکنش #'.(int)($payment['transactionId']??0)]);
            $this->commitInventoryReservations($orderId);
            if($ownsTransaction)$this->pdo->commit();
        }catch(Throwable $e){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function verifyManualPayment(string $id,int $actorId,?string $ip,string $reference,string $note=''): array
    {
        $reference=$this->text($reference,191,true);if(mb_strlen($reference)<4)throw new InvalidArgumentException('شماره پیگیری پرداخت معتبر نیست.');
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT status,payment_status,payment_method,total_toman FROM orders WHERE id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new RuntimeException('سفارش یافت نشد.',404);
            if($row['payment_method']!=='card-transfer'||$row['payment_status']!=='pending'||$row['status']!=='pending_payment')throw new RuntimeException('این سفارش در وضعیت قابل تأیید دستی پرداخت نیست.',409);
            $duplicate=$this->pdo->prepare('SELECT id FROM orders WHERE manual_payment_reference=? AND id<>? LIMIT 1 FOR UPDATE');$duplicate->execute([$reference,$id]);if($duplicate->fetchColumn())throw new RuntimeException('این شماره پیگیری قبلاً برای سفارش دیگری ثبت شده است.',409);
            $amount=(int)$row['total_toman'];if($amount<1||$amount>900000000000000)throw new RuntimeException('مبلغ سفارش برای تأیید دستی معتبر نیست.',409);
            $this->commitInventoryReservations($id);
            $q=$this->pdo->prepare("UPDATE orders SET payment_status='paid',status='paid',payment_reference_id=?,manual_payment_reference=?,paid_amount_irr=?,paid_at=UTC_TIMESTAMP() WHERE id=? AND payment_status='pending'");
            try{$q->execute([$reference,$reference,$amount*10,$id]);}catch(PDOException $e){if((string)$e->getCode()==='23000')throw new RuntimeException('این شماره پیگیری قبلاً ثبت شده است.',409);throw $e;}if($q->rowCount()!==1)throw new RuntimeException('وضعیت پرداخت هم‌زمان تغییر کرده است.',409);
            $q=$this->pdo->prepare("INSERT INTO order_status_history(order_id,old_status,new_status,note,actor_user_id,ip_address) VALUES(?,'pending_payment','paid',?,?,?)");
            $q->execute([$id,$this->text($note,500),$actorId,$ip]);$this->pdo->commit();return $this->getOrder($id)??[];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function listCustomers(array $filters=[]): array
    {
        $limit=max(1,min(100,(int)($filters['limit']??50)));$offset=max(0,min(1000000,(int)($filters['offset']??0)));
        $q=$this->pdo->prepare("SELECT c.id,c.user_id,c.mobile,c.display_name,c.email,c.city,c.province,c.created_at,c.last_order_at,COUNT(o.id) orders_count,COALESCE(SUM(CASE WHEN o.payment_status='paid' THEN o.total_toman ELSE 0 END),0) spent_toman FROM customers c LEFT JOIN orders o ON o.customer_id=c.id GROUP BY c.id ORDER BY c.last_order_at DESC,c.created_at DESC LIMIT ? OFFSET ?");
        $q->bindValue(1,$limit,PDO::PARAM_INT);$q->bindValue(2,$offset,PDO::PARAM_INT);$q->execute();
        return ['items'=>array_map(static fn($r)=>['id'=>(string)$r['id'],'userId'=>$r['user_id']?(string)$r['user_id']:null,'mobile'=>$r['mobile'],'name'=>$r['display_name'],'email'=>$r['email'],'city'=>$r['city'],'province'=>$r['province'],'orders'=>(int)$r['orders_count'],'spent'=>(int)$r['spent_toman'],'joined'=>$r['created_at'],'lastOrderAt'=>$r['last_order_at']],$q->fetchAll(PDO::FETCH_ASSOC))];
    }

    private function loadAuthoritativeItems(array $raw): array
    {
        $ids=[];foreach($raw as $item){if(!is_array($item))throw new InvalidArgumentException('ساختار کالا در سبد خرید معتبر نیست.');$id=$this->text($item['productId']??'',64,true);$ids[$id]=true;}
        $keys=array_keys($ids);$marks=implode(',',array_fill(0,count($keys),'?'));
        $q=$this->pdo->prepare("SELECT p.*,c.slug category_slug FROM products p JOIN categories c ON c.id=p.category_id WHERE p.id IN ($marks) AND p.is_active=1 AND p.deleted_at IS NULL AND p.is_available=1 FOR UPDATE");$q->execute($keys);
        $products=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $p)$products[(string)$p['id']]=$p;
        $lines=[];$remainingStock=[];
        foreach($raw as $item){
            $id=(string)$item['productId'];$p=$products[$id]??null;if(!$p)throw new RuntimeException('یکی از کالاهای سبد خرید دیگر قابل سفارش نیست.',409);
            $qty=(int)($item['qty']??0);if($qty<1||$qty>99)throw new InvalidArgumentException('تعداد یکی از کالاها معتبر نیست.');
            if(!array_key_exists($id,$remainingStock))$remainingStock[$id]=(int)$p['stock'];$readyToShip=(bool)$p['ready_to_ship'];if($remainingStock[$id]>0&&$qty>$remainingStock[$id])throw new RuntimeException('تعداد انتخاب‌شده از موجودی قابل ارسال بیشتر است.',409);if($remainingStock[$id]===0&&$readyToShip)throw new RuntimeException('موجودی آماده ارسال این محصول به پایان رسیده است.',409);$inventoryReserved=$remainingStock[$id]>0;if($inventoryReserved)$remainingStock[$id]-=$qty;
            $variant=(string)($item['variantKey']??'');$parts=explode('|',$variant,4);
            $color=$this->text($item['color']??($parts[1]??''),80);$size=$this->text($item['size']??($parts[2]??''),80);$custom=$this->text($item['customText']??($parts[3]??''),120);if($custom!==''&&!(bool)$p['is_customizable'])throw new RuntimeException('این محصول امکان شخصی‌سازی متنی ندارد.',409);
            $sizePrices=json_decode((string)$p['size_prices_json'],true)?:[];$sizes=json_decode((string)$p['sizes_json'],true)?:[];$colors=json_decode((string)$p['colors_json'],true)?:[];if($sizes&&$size!==''&&!in_array($size,$sizes,true))throw new RuntimeException('اندازه انتخاب‌شده برای این محصول معتبر نیست.',409);if($colors){$allowedColors=array_map(static fn($v)=>is_array($v)?(string)($v['name']??''):(string)$v,$colors);if($color!==''&&!in_array($color,$allowedColors,true))throw new RuntimeException('رنگ انتخاب‌شده برای این محصول معتبر نیست.',409);}$price=(int)$p['price_toman'];
            if($size!==''&&isset($sizePrices[$size])){$price=(int)$sizePrices[$size];if($price<1)throw new RuntimeException('قیمت انتخاب‌شده محصول معتبر نیست.',409);}
            if($price<1)throw new RuntimeException('قیمت محصول برای سفارش تعریف نشده است.',409);
            $variantKey=$variant!==''?$variant:$id.'|'.$color.'|'.$size.'|'.$custom;
            $lineSubtotal=$price*$qty;
            $product=['id'=>$id,'code'=>(string)$p['code'],'title'=>(string)$p['title'],'category'=>(string)$p['category_id'],'price'=>(int)$p['price_toman'],'oldPrice'=>$p['old_price_toman']===null?null:(int)$p['old_price_toman']];
            $lines[]=['product'=>$product,'variantKey'=>$variantKey,'color'=>$color,'size'=>$size,'customText'=>$custom,'qty'=>$qty,'unitPrice'=>$price,'lineSubtotal'=>$lineSubtotal,'remainingLineTotal'=>$lineSubtotal,'lineDiscount'=>0,'alreadyDiscounted'=>$p['old_price_toman']!==null&&(int)$p['old_price_toman']>$price,'appliedCampaigns'=>[],'rawProduct'=>$p,'inventoryReserved'=>$inventoryReserved];
        }
        return $lines;
    }

    private function upsertCustomer(array $c,?array $user): int
    {
        $q=$this->pdo->prepare("INSERT INTO customers(user_id,mobile,display_name,email,province,city,address,postal_code) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE user_id=COALESCE(VALUES(user_id),user_id),display_name=VALUES(display_name),email=COALESCE(VALUES(email),email),province=VALUES(province),city=VALUES(city),address=VALUES(address),postal_code=VALUES(postal_code)");
        $q->execute([$user?(int)$user['id']:null,$c['mobile'],$c['name'],$c['email']?:null,$c['province'],$c['city'],$c['address'],$c['postalCode']]);
        $q=$this->pdo->prepare('SELECT id FROM customers WHERE mobile=?');$q->execute([$c['mobile']]);return (int)$q->fetchColumn();
    }

    private function validateCustomer(mixed $raw): array
    {
        if(!is_array($raw))throw new InvalidArgumentException('اطلاعات گیرنده سفارش معتبر نیست.');
        $name=$this->text($raw['name']??'',120,true);if(mb_strlen($name)<3)throw new InvalidArgumentException('نام گیرنده معتبر نیست.');
        $mobile=\Denavand\Auth\AuthService::normalizeMobile((string)($raw['phone']??$raw['mobile']??''));
        $province=$this->text($raw['province']??'',100,true);$city=$this->text($raw['city']??'',100,true);$address=$this->text($raw['address']??'',1000,true);
        if(mb_strlen($address)<10)throw new InvalidArgumentException('نشانی کامل‌تری وارد کنید.');
        $postal=preg_replace('/\D/','',(string)($raw['postalCode']??''))??'';if(!preg_match('/^[0-9]{10}$/',$postal))throw new InvalidArgumentException('کد پستی باید ده رقم باشد.');
        $email=$this->text($raw['email']??'',191);if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('نشانی ایمیل معتبر نیست.');
        return ['name'=>$name,'mobile'=>$mobile,'email'=>$email,'province'=>$province,'city'=>$city,'address'=>$address,'postalCode'=>$postal,'note'=>$this->text($raw['note']??'',1000)];
    }

    private function enforceCheckoutRateLimit(string $mobile,?string $ip): void
    {
        $bucket=hash('sha256',$mobile.'|'.($ip??'unknown'));$window=gmdate('Y-m-d H:i:00',intdiv(time(),900)*900);
        $q=$this->pdo->prepare("INSERT INTO auth_rate_limits(bucket_hash,action_key,window_started_at,hit_count) VALUES(?,'checkout',?,1) ON DUPLICATE KEY UPDATE hit_count=IF(window_started_at=VALUES(window_started_at),hit_count+1,1),window_started_at=VALUES(window_started_at)");
        $q->execute([$bucket,$window]);$q=$this->pdo->prepare("SELECT hit_count FROM auth_rate_limits WHERE bucket_hash=? AND action_key='checkout'");$q->execute([$bucket]);
        if((int)$q->fetchColumn()>8)throw new RuntimeException('تعداد ثبت سفارش از این شماره و اتصال بیش از حد مجاز است. بعداً دوباره تلاش کنید.',429);
    }

    private function assertIdempotencyOwner(array $order,array $customer,?array $user): void { if((string)($order['customer_mobile']??'')!==$customer['mobile'])throw new RuntimeException('شناسه یکتای سفارش قبلاً برای درخواست دیگری استفاده شده است.',409);$owner=$order['user_id']??null;if($owner!==null&&(!$user||(int)$owner!==(int)$user['id']))throw new RuntimeException('دسترسی به سفارش مجاز نیست.',403); }

    private function findByIdempotency(string $key,bool $lock=false): ?array
    {
        $q=$this->pdo->prepare('SELECT id FROM orders WHERE idempotency_key=?'.($lock?' FOR UPDATE':''));$q->execute([$key]);$id=$q->fetchColumn();return $id?$this->getOrder((string)$id):null;
    }
    private function formatOrderSummary(array $r): array {return ['id'=>(string)$r['id'],'customer'=>$r['customer_name'],'phone'=>$r['customer_mobile'],'city'=>$r['city'],'total'=>(int)$r['total_toman'],'itemsCount'=>(int)$r['total_quantity'],'status'=>(string)$r['status'],'statusKey'=>$this->statusKey((string)$r['status']),'paymentStatus'=>(string)$r['payment_status'],'date'=>(string)$r['created_at'],'customerId'=>(string)$r['customer_id']];}
    private function statusKey(string $s): string {return match($s){'paid','delivered'=>'success','processing','ready_to_ship'=>'warning','shipped'=>'info','cancelled','refunded'=>'error',default=>'warning'};}
    private function text(mixed $v,int $max,bool $required=false): string {if(!is_scalar($v))throw new InvalidArgumentException('مقدار متنی معتبر نیست.');$s=trim((string)$v);if($required&&$s==='')throw new InvalidArgumentException('تکمیل اطلاعات سفارش ضروری است.');if(mb_strlen($s)>$max)throw new InvalidArgumentException('طول یکی از فیلدهای سفارش بیش از حد مجاز است.');return $s;}
    private function nonNegativeInt(mixed $v,string $label): int {if(!(is_int($v)||(is_string($v)&&preg_match('/^[0-9]{1,12}$/',$v)))||(int)$v<0)throw new InvalidArgumentException($label.' معتبر نیست.');return (int)$v;}
    private function stringList(mixed $v): array {if(!is_array($v))return [];return array_values(array_unique(array_filter(array_map(fn($x)=>is_scalar($x)?trim((string)$x):'',$v))));}
    private function like(string $v): string {return str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$v);}
}
