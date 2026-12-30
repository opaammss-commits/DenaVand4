<?php
declare(strict_types=1);

namespace Denavand\Orders;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class DiscountService
{
    public function __construct(private PDO $pdo) {}

    public function listCampaigns(): array
    {
        $rows = $this->pdo->query('SELECT * FROM discount_campaigns ORDER BY priority ASC,created_at DESC')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn(array $row): array => $this->formatCampaign($row), $rows);
    }

    public function getSettings(): array
    {
        $row = $this->pdo->query('SELECT settings_json FROM discount_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        return $this->decode($row['settings_json'] ?? null, [
            'allowStacking'=>false,'maxStackedDiscounts'=>2,'stackMode'=>'sequential','preventAlreadyDiscounted'=>true
        ]);
    }

    public function saveSettings(array $input, int $actorId): array
    {
        $settings = [
            'allowStacking'=>!empty($input['allowStacking']),
            'maxStackedDiscounts'=>max(1,min(10,(int)($input['maxStackedDiscounts']??2))),
            'stackMode'=>($input['stackMode']??'sequential')==='additive'?'additive':'sequential',
            'preventAlreadyDiscounted'=>($input['preventAlreadyDiscounted']??true)!==false,
        ];
        $stmt=$this->pdo->prepare('INSERT INTO discount_settings(id,settings_json,updated_by) VALUES(1,?,?) ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json),updated_by=VALUES(updated_by)');
        $stmt->execute([json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$actorId]);
        return $settings;
    }

    public function saveCampaign(array $input,int $actorId): array
    {
        $id=$this->text($input['id']??('cmp_'.bin2hex(random_bytes(8))),64,true);
        $title=$this->text($input['title']??'',160,true);
        $application=($input['application']??'coupon')==='automatic'?'automatic':'coupon';
        $type=($input['type']??'percent')==='fixed'?'fixed':'percent';
        $value=max(0,(int)($input['value']??0));
        if($type==='percent')$value=min(100,$value);
        $priority=max(1,min(999,(int)($input['priority']??10)));
        $scope=in_array(($input['scope']??'store'),['store','products','categories'],true)?$input['scope']:'store';
        $coupons=is_array($input['coupons']??null)?$input['coupons']:[];
        if($application==='coupon'&&count($coupons)>500)throw new InvalidArgumentException('تعداد کدهای این کمپین بیش از حد مجاز است.');
        if($application==='automatic')$coupons=[];
        $config=[
            'description'=>$this->text($input['description']??'',600),
            'application'=>$application,'type'=>$type,'value'=>$value,
            'maxDiscountAmount'=>max(0,(int)($input['maxDiscountAmount']??0)),
            'scope'=>$scope,'active'=>!empty($input['active']),
            'stackable'=>!empty($input['stackable']),'priority'=>$priority,
            'minOrderAmount'=>max(0,(int)($input['minOrderAmount']??0)),
            'minQuantity'=>max(1,min(999,(int)($input['minQuantity']??1))),
            'startDate'=>$this->text($input['startDate']??'',10),
            'startTime'=>$this->time($input['startTime']??'00:00'),
            'endDate'=>$this->text($input['endDate']??'',10),
            'endTime'=>$this->time($input['endTime']??'23:59'),
            'maxTotalUsage'=>max(0,(int)($input['maxTotalUsage']??0)),
            'maxUsagePerCustomer'=>max(0,(int)($input['maxUsagePerCustomer']??0)),
            'firstPurchaseOnly'=>!empty($input['firstPurchaseOnly']),
            'eligibleProducts'=>$this->stringList($input['eligibleProducts']??[]),
            'excludedProducts'=>$this->stringList($input['excludedProducts']??[]),
            'eligibleCategories'=>$this->stringList($input['eligibleCategories']??[]),
            'eligibleCustomers'=>$this->stringList($input['eligibleCustomers']??[]),
        ];
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('INSERT INTO discount_campaigns(id,title,application,is_active,priority,config_json,created_by,updated_by) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),application=VALUES(application),is_active=VALUES(is_active),priority=VALUES(priority),config_json=VALUES(config_json),updated_by=VALUES(updated_by)');
            $q->execute([$id,$title,$application,$config['active']?1:0,$priority,json_encode($config,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$actorId,$actorId]);
            $existing=$this->pdo->prepare('SELECT code,used_count FROM discount_coupons WHERE campaign_id=? FOR UPDATE');$existing->execute([$id]);
            $used=[];foreach($existing->fetchAll(PDO::FETCH_ASSOC) as $row)$used[(string)$row['code']]=(int)$row['used_count'];
            $keep=[];
            foreach($coupons as $coupon){
                if(!is_array($coupon))continue;
                $code=$this->normalizeCode((string)($coupon['code']??''));if($code==='')continue;
                if(isset($keep[$code]))continue;$keep[$code]=true;
                $owner=$this->pdo->prepare('SELECT campaign_id FROM discount_coupons WHERE code=? LIMIT 1 FOR UPDATE');$owner->execute([$code]);$ownerId=$owner->fetchColumn();if($ownerId!==false&&(string)$ownerId!==$id)throw new RuntimeException('این کد تخفیف قبلاً به کمپین دیگری اختصاص یافته است.',409);
                $q=$this->pdo->prepare('INSERT INTO discount_coupons(campaign_id,code,is_active,max_usage,used_count) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE campaign_id=VALUES(campaign_id),is_active=VALUES(is_active),max_usage=VALUES(max_usage)');
                $q->execute([$id,$code,($coupon['active']??true)!==false?1:0,max(0,(int)($coupon['maxUsage']??0)),$used[$code]??0]);
            }
            foreach($used as $code=>$count){if(!isset($keep[$code])){$q=$this->pdo->prepare('UPDATE discount_coupons SET is_active=0 WHERE campaign_id=? AND code=?');$q->execute([$id,$code]);}}
            $this->pdo->commit();
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        $q=$this->pdo->prepare('SELECT * FROM discount_campaigns WHERE id=?');$q->execute([$id]);return $this->formatCampaign($q->fetch(PDO::FETCH_ASSOC)?:[]);
    }

    public function deleteCampaign(string $id): void
    {
        $q=$this->pdo->prepare('SELECT COUNT(*) FROM discount_redemptions WHERE campaign_id=?');$q->execute([$id]);
        if((int)$q->fetchColumn()>0)throw new RuntimeException('کمپینی که سابقه استفاده دارد قابل حذف نیست؛ آن را غیرفعال کنید.',409);
        $q=$this->pdo->prepare('DELETE FROM discount_campaigns WHERE id=?');$q->execute([$id]);
        if($q->rowCount()!==1)throw new RuntimeException('کمپین موردنظر یافت نشد.',404);
    }

    /** Called inside the order transaction; row locks serialize usage-limit checks. */
    public function evaluate(array $lines,array $couponCodes,array $customer): array
    {
        $rows=$this->pdo->query('SELECT * FROM discount_campaigns WHERE is_active=1 ORDER BY priority ASC,id ASC FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
        $campaigns=[];
        foreach($rows as $row){
            $c=$this->decode($row['config_json'],[]);$c['id']=(string)$row['id'];$c['title']=(string)$row['title'];$c['application']=(string)$row['application'];$c['active']=(bool)$row['is_active'];$c['usedCount']=(int)$row['used_count'];$c['priority']=(int)$row['priority'];$c['coupons']=[];
            $campaigns[$c['id']]=$c;
        }
        if($campaigns){
            $ids=array_keys($campaigns);$marks=implode(',',array_fill(0,count($ids),'?'));
            $q=$this->pdo->prepare("SELECT * FROM discount_coupons WHERE campaign_id IN ($marks) FOR UPDATE");$q->execute($ids);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $coupon){$campaigns[(string)$coupon['campaign_id']]['coupons'][]=['code'=>$coupon['code'],'active'=>(bool)$coupon['is_active'],'maxUsage'=>(int)$coupon['max_usage'],'usedCount'=>(int)$coupon['used_count']];}
        }
        $settingsRow=$this->pdo->query('SELECT settings_json FROM discount_settings WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);$settings=$this->decode($settingsRow['settings_json']??null,['allowStacking'=>false,'maxStackedDiscounts'=>2,'stackMode'=>'sequential','preventAlreadyDiscounted'=>true]);
        $settings['allowStacking']=(bool)($settings['allowStacking']??false);$settings['maxStackedDiscounts']=max(1,min(10,(int)($settings['maxStackedDiscounts']??2)));$settings['stackMode']=($settings['stackMode']??'sequential')==='additive'?'additive':'sequential';$settings['preventAlreadyDiscounted']=($settings['preventAlreadyDiscounted']??true)!==false;
        $rawSubtotal=array_sum(array_map(fn($l)=>(int)$l['lineSubtotal'],$lines));
        $totalQty=array_sum(array_map(fn($l)=>(int)$l['qty'],$lines));
        $rejected=[];$candidates=[];
        foreach($campaigns as $campaign){
            if($campaign['application']!=='automatic')continue;
            if($this->baseEligible($campaign,null,$customer))$candidates[]=['campaign'=>$campaign,'coupon'=>null,'automatic'=>true,'code'=>''];
        }
        $seen=[];
        foreach($couponCodes as $raw){
            $code=$this->normalizeCode((string)$raw);if($code==='')continue;
            if(isset($seen[$code])){$rejected[]=['code'=>$code,'reasonCode'=>'duplicate_code','message'=>'این کد تخفیف تکراری است.'];continue;}$seen[$code]=true;
            $foundCampaign=null;$foundCoupon=null;
            foreach($campaigns as $campaign){if($campaign['application']!=='coupon')continue;foreach($campaign['coupons'] as $coupon){if($coupon['code']===$code){$foundCampaign=$campaign;$foundCoupon=$coupon;break 2;}}}
            if(!$foundCampaign||!$foundCoupon){$rejected[]=['code'=>$code,'reasonCode'=>'not_found','message'=>'کد تخفیف معتبر نیست.'];continue;}
            $reason=$this->baseEligible($foundCampaign,$foundCoupon,$customer);
            if($reason!==true){$rejected[]=['code'=>$code,'reasonCode'=>'ineligible','message'=>$reason];continue;}
            if($rawSubtotal<(int)$foundCampaign['minOrderAmount']){$rejected[]=['code'=>$code,'reasonCode'=>'min_order','message'=>'مبلغ سفارش به حداقل لازم برای این کد نرسیده است.'];continue;}
            $eligible=$this->eligibleLines($lines,$foundCampaign,(bool)$settings['preventAlreadyDiscounted']);
            if(!$eligible){$rejected[]=['code'=>$code,'reasonCode'=>'no_eligible_items','message'=>'کالای مشمول این کد در سبد خرید وجود ندارد.'];continue;}
            $qty=array_sum(array_map(fn($l)=>(int)$l['qty'],$eligible));
            if($qty<(int)$foundCampaign['minQuantity']){$rejected[]=['code'=>$code,'reasonCode'=>'min_qty','message'=>'تعداد کالاهای مشمول کمتر از حداقل لازم است.'];continue;}
            $candidates[]=['campaign'=>$foundCampaign,'coupon'=>$foundCoupon,'automatic'=>false,'code'=>$code];
        }
        usort($candidates,static function($a,$b){$p=((int)$a['campaign']['priority'])<=>((int)$b['campaign']['priority']);return $p!==0?$p:((int)$a['automatic'])<=>((int)$b['automatic']);});
        $applied=[];
        foreach($candidates as $candidate){
            $c=$candidate['campaign'];$automatic=$candidate['automatic'];$code=$candidate['code'];
            if($applied){
                $hasLocked=(bool)array_filter($applied,fn($d)=>!$d['stackable']);
                if(empty($settings['allowStacking'])||$hasLocked||empty($c['stackable'])){if(!$automatic)$rejected[]=['code'=>$code,'reasonCode'=>'stacking_blocked','message'=>'ترکیب این تخفیف با تخفیف فعال مجاز نیست.'];continue;}
                if(count($applied)>=(int)$settings['maxStackedDiscounts']){if(!$automatic)$rejected[]=['code'=>$code,'reasonCode'=>'max_stacked','message'=>'حداکثر تعداد تخفیف‌های قابل ترکیب اعمال شده است.'];continue;}
            }
            if(array_filter($applied,fn($d)=>$d['campaignId']===$c['id'])){if(!$automatic)$rejected[]=['code'=>$code,'reasonCode'=>'duplicate_code','message'=>'از این کمپین قبلاً در همین سفارش استفاده شده است.'];continue;}
            $eligible=$this->eligibleLines($lines,$c,(bool)$settings['preventAlreadyDiscounted']);
            if(!$eligible)continue;
            $currentBase=array_sum(array_map(fn($l)=>(int)($settings['stackMode']==='sequential'?$l['remainingLineTotal']:$l['lineSubtotal']),$lines));
            if($rawSubtotal<(int)$c['minOrderAmount'])continue;
            $eligibleBase=array_sum(array_map(fn($l)=>(int)($settings['stackMode']==='sequential'?$l['remainingLineTotal']:$l['lineSubtotal']),$eligible));
            $remaining=array_sum(array_map(fn($l)=>(int)$l['remainingLineTotal'],$eligible));
            $amount=$this->discountAmount($c,min($eligibleBase,$currentBase));
            $amount=min($amount,$remaining);
            if($amount<=0){if(!$automatic)$rejected[]=['code'=>$code,'reasonCode'=>'zero_value','message'=>'مبلغ تخفیف قابل اعمال صفر است.'];continue;}
            $distributed=0;$indices=array_keys($eligible);
            foreach($indices as $n=>$idx){
                $weight=(int)($settings['stackMode']==='sequential'?$lines[$idx]['remainingLineTotal']:$lines[$idx]['lineSubtotal']);
                $share=$n===count($indices)-1?$amount-$distributed:(int)round($amount*$weight/max(1,$eligibleBase));
                $share=max(0,min((int)$lines[$idx]['remainingLineTotal'],$share));
                $lines[$idx]['remainingLineTotal']-=$share;$lines[$idx]['lineDiscount']+=$share;$distributed+=$share;
                if($share>0)$lines[$idx]['appliedCampaigns'][]=['campaignId'=>$c['id'],'title'=>$c['title'],'couponCode'=>$candidate['coupon']['code']??'','amount'=>$share];
            }
            if($distributed<=0)continue;
            $applied[]=['campaignId'=>$c['id'],'title'=>$c['title'],'couponCode'=>$candidate['coupon']['code']??'','automatic'=>$automatic,'amount'=>$distributed,'stackable'=>(bool)$c['stackable']];
        }
        foreach($rejected as $r){if(in_array($r['code'],$seen,true))throw new InvalidArgumentException($r['message']);}
        $totalDiscount=min($rawSubtotal,array_sum(array_column($applied,'amount')));
        return ['rawSubtotal'=>$rawSubtotal,'totalQuantity'=>$totalQty,'totalDiscount'=>$totalDiscount,'finalSubtotal'=>max(0,$rawSubtotal-$totalDiscount),'lines'=>$lines,'appliedDiscounts'=>$applied,'settings'=>$settings];
    }

    public function recordRedemptions(string $orderId,int $customerId,string $mobile,array $discounts): void
    {
        foreach($discounts as $discount){
            $q=$this->pdo->prepare('INSERT INTO discount_redemptions(order_id,campaign_id,coupon_code,customer_id,customer_mobile,discount_toman) VALUES(?,?,?,?,?,?)');
            $q->execute([$orderId,$discount['campaignId'],$discount['couponCode']?:null,$customerId,$mobile,(int)$discount['amount']]);
            $q=$this->pdo->prepare('UPDATE discount_campaigns SET used_count=used_count+1,total_discount_toman=total_discount_toman+?,orders_count=orders_count+1 WHERE id=?');
            $q->execute([(int)$discount['amount'],$discount['campaignId']]);
            if($discount['couponCode']!==''){$q=$this->pdo->prepare('UPDATE discount_coupons SET used_count=used_count+1 WHERE campaign_id=? AND code=?');$q->execute([$discount['campaignId'],$discount['couponCode']]);}
        }
    }

    public function releaseRedemptions(string $orderId): void
    {
        $q=$this->pdo->prepare('SELECT campaign_id,coupon_code,discount_toman FROM discount_redemptions WHERE order_id=? FOR UPDATE');$q->execute([$orderId]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $u=$this->pdo->prepare('UPDATE discount_campaigns SET used_count=GREATEST(used_count-1,0),total_discount_toman=GREATEST(total_discount_toman-?,0),orders_count=GREATEST(orders_count-1,0) WHERE id=?');
            $u->execute([(int)$row['discount_toman'],(string)$row['campaign_id']]);
            if(!empty($row['coupon_code'])){$u=$this->pdo->prepare('UPDATE discount_coupons SET used_count=GREATEST(used_count-1,0) WHERE campaign_id=? AND code=?');$u->execute([(string)$row['campaign_id'],(string)$row['coupon_code']]);}
        }
        $q=$this->pdo->prepare('DELETE FROM discount_redemptions WHERE order_id=?');$q->execute([$orderId]);
    }

    private function baseEligible(array $c,?array $coupon,array $customer): true|string
    {
        if(empty($c['active']))return 'این کمپین غیرفعال است.';
        $now=time();$start=trim((string)($c['startDate']??''));$end=trim((string)($c['endDate']??''));
        if($start!==''&&($t=strtotime($start.' '.($c['startTime']??'00:00'))) !== false&&$now<$t)return 'زمان شروع تخفیف هنوز فرا نرسیده است.';
        if($end!==''&&($t=strtotime($end.' '.($c['endTime']??'23:59').':59')) !== false&&$now>$t)return 'مهلت استفاده از تخفیف پایان یافته است.';
        $max=(int)($c['maxTotalUsage']??0);if($max>0&&(int)$c['usedCount']>=$max)return 'سقف استفاده از این کمپین تکمیل شده است.';
        if($coupon){if(empty($coupon['active']))return 'این کد تخفیف غیرفعال است.';$cm=(int)$coupon['maxUsage'];if($cm>0&&(int)$coupon['usedCount']>=$cm)return 'سقف استفاده از این کد تکمیل شده است.';}
        $tokens=is_array($c['eligibleCustomers']??null)?$c['eligibleCustomers']:[];
        $identity=array_filter([(string)($customer['id']??''),(string)($customer['email']??''),(string)($customer['mobile']??'')]);
        if($tokens&&!array_intersect(array_map('strtolower',$tokens),array_map('strtolower',$identity)))return 'این تخفیف برای حساب یا شماره شما فعال نیست.';
        if(!empty($c['firstPurchaseOnly'])&&$this->hasPriorOrder($customer))return 'این تخفیف فقط برای اولین خرید است.';
        $limit=(int)($c['maxUsagePerCustomer']??0);if($limit>0&&$this->customerUsage((string)$c['id'],$customer)>=$limit)return 'سقف استفاده شما از این کمپین تکمیل شده است.';
        return true;
    }

    private function hasPriorOrder(array $customer): bool
    {
        $q=$this->pdo->prepare("SELECT COUNT(*) FROM orders WHERE status<>'cancelled' AND (customer_mobile=? OR (? IS NOT NULL AND user_id=?))");
        $q->execute([(string)$customer['mobile'],$customer['userId']??null,$customer['userId']??null]);return (int)$q->fetchColumn()>0;
    }

    private function customerUsage(string $campaignId,array $customer): int
    {
        $q=$this->pdo->prepare('SELECT COUNT(*) FROM discount_redemptions WHERE campaign_id=? AND (customer_mobile=? OR (? IS NOT NULL AND customer_id=?))');
        $q->execute([$campaignId,(string)$customer['mobile'],$customer['id']??null,$customer['id']??null]);return (int)$q->fetchColumn();
    }

    private function eligibleLines(array $lines,array $campaign,bool $prevent): array
    {
        $out=[];$scope=(string)($campaign['scope']??'store');$ids=$campaign['eligibleProducts']??[];$cats=$campaign['eligibleCategories']??[];$excluded=$campaign['excludedProducts']??[];
        foreach($lines as $i=>$line){
            if(!empty($line['alreadyDiscounted'])&&$prevent)continue;
            $pid=(string)$line['product']['id'];$cat=(string)$line['product']['category'];
            if(in_array($pid,$excluded,true))continue;
            if($scope==='products'&&!in_array($pid,$ids,true))continue;
            if($scope==='categories'&&!in_array($cat,$cats,true))continue;
            if($scope==='store'&&$ids&&!in_array($pid,$ids,true))continue;
            if((int)$line['remainingLineTotal']>0)$out[$i]=$line;
        }
        return $out;
    }

    private function discountAmount(array $c,int $base): int
    {
        if($base<=0)return 0;
        $amount=($c['type']??'percent')==='fixed'?(int)($c['value']??0):(int)round($base*max(0,min(100,(int)($c['value']??0)))/100);
        $cap=(int)($c['maxDiscountAmount']??0);if(($c['type']??'percent')==='percent'&&$cap>0)$amount=min($amount,$cap);
        return max(0,min($base,$amount));
    }

    private function formatCampaign(array $row): array
    {
        $config=$this->decode($row['config_json']??null,[]);
        $q=$this->pdo->prepare('SELECT code,is_active,max_usage,used_count,created_at FROM discount_coupons WHERE campaign_id=? ORDER BY id ASC');$q->execute([(string)$row['id']]);
        $config['id']=(string)$row['id'];$config['title']=(string)$row['title'];$config['application']=(string)$row['application'];$config['active']=(bool)$row['is_active'];$config['priority']=(int)$row['priority'];$config['usedCount']=(int)$row['used_count'];$config['totalDiscountGranted']=(int)$row['total_discount_toman'];$config['ordersCount']=(int)$row['orders_count'];
        $config['coupons']=array_map(fn($c)=>['code'=>$c['code'],'active'=>(bool)$c['is_active'],'maxUsage'=>(int)$c['max_usage'],'usedCount'=>(int)$c['used_count'],'createdAt'=>$c['created_at']],$q->fetchAll(PDO::FETCH_ASSOC));
        return $config;
    }

    private function decode(mixed $json,array $fallback): array {if(!is_string($json)||$json==='')return $fallback;$v=json_decode($json,true);return is_array($v)?$v:$fallback;}
    private function normalizeCode(string $v): string {return strtoupper(preg_replace('/[^A-Z0-9_-]/','',trim($v))??'');}
    private function text(mixed $v,int $max,bool $required=false): string {if(!is_scalar($v))throw new InvalidArgumentException('مقدار متنی معتبر نیست.');$s=trim((string)$v);if($required&&$s==='')throw new InvalidArgumentException('تکمیل فیلدهای الزامی ضروری است.');if(mb_strlen($s)>$max)throw new InvalidArgumentException('طول فیلد بیش از حد مجاز است.');return $s;}
    private function time(mixed $v): string {$s=$this->text($v,5);return preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/',$s)?$s:'00:00';}
    private function stringList(mixed $v): array {if(!is_array($v))return [];$out=[];foreach(array_slice($v,0,500) as $item){if(is_scalar($item)&&trim((string)$item)!=='')$out[]=$this->text($item,191);}return array_values(array_unique($out));}
}
