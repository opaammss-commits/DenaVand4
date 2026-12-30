<?php
declare(strict_types=1);

namespace Denavand\Payment\Adapters;

use Throwable;

/**
 * Zibal IPG adapter. Amounts are sent and verified in Iranian Rials.
 * Browser callback values are never treated as payment proof.
 */
final class ZibalAdapter extends AbstractStubAdapter
{
    private const API_BASE = 'https://gateway.zibal.ir/v1';
    private const PAYMENT_BASE = 'https://gateway.zibal.ir/start/';

    public function getProviderKey(): string { return 'zibal'; }

    public function getMetadata(): array
    {
        return [
            'key'=>'zibal',
            'name'=>'زیبال (Zibal)',
            'region'=>'IR',
            'description'=>'درگاه پرداخت زیبال با درخواست و تأیید سروربه‌سرور.',
            'supportsSandbox'=>true,
            'supportsConnectionTest'=>false,
            'allowedRedirectHosts'=>['gateway.zibal.ir'],
            'credentialFields'=>[
                ['name'=>'merchant_id','label'=>'شناسه پذیرنده (Merchant)','required'=>true,'secret'=>true,'placeholder'=>'zibal / merchant key'],
            ],
        ];
    }

    public function validateCredentials(array $credentials,string $environment): array
    {
        $base=parent::validateCredentials($credentials,$environment);
        $merchant=trim((string)($credentials['merchant_id']??''));
        if($merchant!==''&&(strlen($merchant)>128||preg_match('/[\r\n\x00-\x1F]/',$merchant)))$base['errors']['merchant_id']='شناسه پذیرنده زیبال معتبر نیست.';
        $base['ok']=$base['errors']===[];
        return $base;
    }

    public function testConnection(array $credentials,string $environment): array
    {
        $validation=$this->validateCredentials($credentials,$environment);
        return [
            'supported'=>false,
            'ok'=>false,
            'status'=>$validation['ok']?'disconnected':'unconfigured',
            'message'=>$validation['ok']
                ? 'زیبال endpoint مستقل و بدون ایجاد تراکنش برای آزمون پذیرنده ارائه نمی‌کند. اتصال فقط پس از یک درخواست پرداخت واقعی و پاسخ معتبر تأیید می‌شود.'
                : 'شناسه پذیرنده زیبال را تکمیل کنید.',
        ];
    }

    public function initiatePayment(array $context,array $credentials,string $environment): array
    {
        $validation=$this->validateCredentials($credentials,$environment);
        if(!$validation['ok'])return ['ok'=>false,'gatewayStatusCode'=>'INVALID_CREDENTIALS','errorMessage'=>'شناسه پذیرنده زیبال معتبر نیست.'];
        $amount=(int)($context['amountIrr']??0);
        $orderId=trim((string)($context['orderId']??''));
        $callback=trim((string)($context['callbackUrl']??''));
        if($amount<1000||$amount>900000000000000||$orderId===''||strlen($orderId)>64||!filter_var($callback,FILTER_VALIDATE_URL)||strtolower((string)parse_url($callback,PHP_URL_SCHEME))!=='https') {
            return ['ok'=>false,'gatewayStatusCode'=>'INVALID_PAYMENT_CONTEXT','errorMessage'=>'اطلاعات سفارش برای ایجاد تراکنش زیبال معتبر نیست.'];
        }
        $payload=[
            'merchant'=>trim((string)$credentials['merchant_id']),
            'amount'=>$amount,
            'callbackUrl'=>$callback,
            'description'=>mb_substr((string)($context['description']??('DENAVAND order '.$orderId)),0,200),
            'orderId'=>$orderId,
        ];
        $mobile=preg_replace('/\D/','',(string)($context['mobile']??''))??'';
        if(preg_match('/^09[0-9]{9}$/',$mobile))$payload['mobile']=$mobile;
        $response=$this->postJson(self::API_BASE.'/request',$payload);
        if(!$response['ok']){$uncertain=in_array($response['code'],['NETWORK_ERROR','EMPTY_RESPONSE','INVALID_JSON'],true)||preg_match('/^HTTP_5[0-9]{2}$/',$response['code'])===1;return ['ok'=>false,'uncertain'=>$uncertain,'gatewayStatusCode'=>$response['code'],'errorMessage'=>$uncertain?'پاسخ قطعی از زیبال دریافت نشد؛ برای جلوگیری از پرداخت تکراری، نتیجه در وضعیت بررسی باقی می‌ماند.':$response['message']];}
        $data=$response['data'];$result=(int)($data['result']??0);$trackId=(string)($data['trackId']??'');
        if($result!==100||!preg_match('/^[1-9][0-9]{0,19}$/',$trackId)) {
            return ['ok'=>false,'gatewayStatusCode'=>(string)$result,'errorMessage'=>$this->safeMessage($data['message']??'زیبال درخواست پرداخت را نپذیرفت.')];
        }
        return [
            'ok'=>true,
            'authority'=>$trackId,
            'redirectUrl'=>self::PAYMENT_BASE.rawurlencode($trackId),
            'gatewayStatusCode'=>'100',
        ];
    }

    public function verifyCallback(array $transaction,array $callbackQuery,array $credentials,string $environment): array
    {
        $trackId=(string)($transaction['authority']??'');
        if(!preg_match('/^[1-9][0-9]{0,19}$/',$trackId))return ['verified'=>false,'status'=>'failed','gatewayStatusCode'=>'INVALID_TRACK_ID','errorMessage'=>'شناسه تراکنش زیبال معتبر نیست.'];
        $callbackTrack=trim((string)($callbackQuery['trackId']??''));
        if($callbackTrack!==''&&!hash_equals($trackId,$callbackTrack))return ['verified'=>false,'status'=>'failed','gatewayStatusCode'=>'TRACK_ID_MISMATCH','errorMessage'=>'شناسه بازگشت درگاه با تراکنش ثبت‌شده مطابقت ندارد.'];
        $callbackOrder=trim((string)($callbackQuery['orderId']??''));if($callbackOrder!==''&&!hash_equals((string)($transaction['order_id']??''),$callbackOrder))return ['verified'=>false,'status'=>'failed','gatewayStatusCode'=>'CALLBACK_ORDER_MISMATCH','errorMessage'=>'شناسه سفارش بازگشتی با تراکنش ثبت‌شده مطابقت ندارد.'];
        $validation=$this->validateCredentials($credentials,$environment);
        if(!$validation['ok'])return ['verified'=>false,'status'=>'failed','gatewayStatusCode'=>'INVALID_CREDENTIALS','errorMessage'=>'تنظیمات پذیرنده زیبال معتبر نیست.'];
        $response=$this->postJson(self::API_BASE.'/verify',[
            'merchant'=>trim((string)$credentials['merchant_id']),
            'trackId'=>(int)$trackId,
        ]);
        if(!$response['ok'])return ['verified'=>false,'status'=>'verifying','gatewayStatusCode'=>$response['code'],'errorMessage'=>'نتیجه تراکنش از زیبال هنوز قطعی نیست؛ برای جلوگیری از پرداخت تکراری، سفارش در وضعیت بررسی باقی ماند.'];
        $data=$response['data'];$result=(int)($data['result']??0);
        if($result===201){
            // Zibal omits amount/reference on an already-verified response; reconcile via its inquiry endpoint.
            $inquiry=$this->postJson(self::API_BASE.'/inquiry',['merchant'=>trim((string)$credentials['merchant_id']),'trackId'=>(int)$trackId]);
            if(!$inquiry['ok'])return ['verified'=>false,'status'=>'verifying','gatewayStatusCode'=>'INQUIRY_'.$inquiry['code'],'errorMessage'=>'تراکنش قبلاً تأیید شده؛ استعلام تکمیلی زیبال ناموفق بود و نیازمند بررسی مجدد است.'];
            $data=$inquiry['data'];
            if((int)($data['result']??0)!==100)return ['verified'=>false,'status'=>'verifying','gatewayStatusCode'=>'INQUIRY_'.(string)($data['result']??0),'errorMessage'=>'استعلام تراکنش قبلاً تأییدشده ناموفق بود و نیازمند بررسی مجدد است.'];
            if((int)($data['status']??0)!==1){$inquiryStatus=(int)($data['status']??0);$pending=in_array($inquiryStatus,[-1,2],true);return ['verified'=>false,'status'=>$pending?'verifying':'failed','gatewayStatusCode'=>'INQUIRY_STATUS_'.$inquiryStatus,'errorMessage'=>$pending?'وضعیت تراکنش در زیبال هنوز نهایی نشده است.':'استعلام زیبال پرداخت تأییدشده را نشان نمی‌دهد.'];}
            $inquiryOrder=trim((string)($data['orderId']??''));if($inquiryOrder!==''&&!hash_equals((string)($transaction['order_id']??''),$inquiryOrder))return ['verified'=>false,'status'=>'failed','gatewayStatusCode'=>'INQUIRY_ORDER_MISMATCH','errorMessage'=>'شناسه سفارش در استعلام زیبال مطابقت ندارد.'];
        }elseif($result!==100){
            return ['verified'=>false,'status'=>'failed','gatewayStatusCode'=>(string)$result,'errorMessage'=>$this->safeMessage($data['message']??'تأیید پرداخت توسط زیبال انجام نشد.'),'sanitizedMeta'=>['result'=>$result]];
        }
        $amount=(int)($data['amount']??0);
        $reference=trim((string)($data['refNumber']??$data['referenceId']??''));
        if($amount<1||$reference==='')return ['verified'=>false,'status'=>'failed','gatewayStatusCode'=>'INCOMPLETE_VERIFY_RESPONSE','errorMessage'=>'پاسخ تأیید یا استعلام زیبال فاقد مبلغ یا شماره مرجع معتبر است.'];
        $responseOrder=trim((string)($data['orderId']??''));if($responseOrder!==''&&!hash_equals((string)($transaction['order_id']??''),$responseOrder))return ['verified'=>false,'status'=>'failed','gatewayStatusCode'=>'ORDER_ID_MISMATCH','errorMessage'=>'شناسه سفارش در پاسخ زیبال مطابقت ندارد.'];
        $card=trim((string)($data['cardNumber']??$data['cardPan']??''));
        return [
            'verified'=>true,
            'status'=>'paid',
            'referenceId'=>mb_substr($reference,0,191),
            'verifiedAmountIrr'=>$amount,
            'cardPanMasked'=>$card!==''?mb_substr($card,0,32):null,
            'gatewayStatusCode'=>'100',
            'sanitizedMeta'=>['result'=>$result,'trackId'=>$trackId],
        ];
    }

    /** @return array{ok:bool,data:array<string,mixed>,code:string,message:string} */
    private function postJson(string $url,array $payload): array
    {
        if(!function_exists('curl_init'))return ['ok'=>false,'data'=>[],'code'=>'CURL_UNAVAILABLE','message'=>'افزونه cURL روی هاست فعال نیست.'];
        $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $ch=curl_init($url);
        if($ch===false)return ['ok'=>false,'data'=>[],'code'=>'CURL_INIT_FAILED','message'=>'امکان برقراری ارتباط امن با زیبال وجود ندارد.'];
        curl_setopt_array($ch,[
            CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>$json,
            CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>5,
            CURLOPT_TIMEOUT=>15,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
        ]);
        try{
            $raw=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);
        }catch(Throwable $e){curl_close($ch);return ['ok'=>false,'data'=>[],'code'=>'NETWORK_ERROR','message'=>'ارتباط با وب‌سرویس زیبال ناموفق بود.'];}
        curl_close($ch);
        if(!is_string($raw)||$raw===''||strlen($raw)>65536)return ['ok'=>false,'data'=>[],'code'=>'EMPTY_RESPONSE','message'=>'پاسخ معتبر از وب‌سرویس زیبال دریافت نشد.'];
        $data=json_decode($raw,true);
        if(!is_array($data))return ['ok'=>false,'data'=>[],'code'=>'INVALID_JSON','message'=>'ساختار پاسخ وب‌سرویس زیبال معتبر نیست.'];
        if($http<200||$http>=300)return ['ok'=>false,'data'=>$data,'code'=>'HTTP_'.$http,'message'=>'وب‌سرویس زیبال پاسخ موفقی برنگرداند.'];
        return ['ok'=>true,'data'=>$data,'code'=>'200','message'=>''];
    }

    private function safeMessage(mixed $value): string
    {
        $message=is_scalar($value)?trim((string)$value):'';
        return $message!==''?mb_substr($message,0,250):'درخواست به زیبال ناموفق بود.';
    }
}
