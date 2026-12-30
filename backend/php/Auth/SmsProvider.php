<?php
declare(strict_types=1);
namespace Denavand\Auth;
use RuntimeException;
final class SmsProvider {
 public function send(string $mobile,string $message): void {
  $url=(string)(getenv('DENAVAND_SMS_ENDPOINT')?:''); $method=strtoupper((string)(getenv('DENAVAND_SMS_METHOD')?:'POST'));
  if($url===''||!filter_var($url,FILTER_VALIDATE_URL)||!str_starts_with($url,'https://')) throw new RuntimeException('سرویس پیامک روی سرور پیکربندی نشده است.',503);
  if(!function_exists('curl_init')) throw new RuntimeException('افزونه cURL روی سرور فعال نیست.',503);
  $template=(string)(getenv('DENAVAND_SMS_JSON_TEMPLATE')?:'');
  if($template==='') throw new RuntimeException('قالب درخواست سرویس پیامک تنظیم نشده است.',503);
  $payload=str_replace(['{{to}}','{{message}}'],[json_encode($mobile),json_encode($message)],$template);
  json_decode($payload,true); if(json_last_error()!==JSON_ERROR_NONE) throw new RuntimeException('قالب JSON سرویس پیامک معتبر نیست.',503);
  $headers=['Content-Type: application/json','Accept: application/json']; $auth=(string)(getenv('DENAVAND_SMS_AUTH_HEADER')?:''); $value=(string)(getenv('DENAVAND_SMS_AUTH_VALUE')?:'');
  if($auth!==''&&$value!=='') $headers[]=$auth.': '.$value;
  $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_POSTFIELDS=>$payload,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
  $response=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $error=curl_error($ch); curl_close($ch);
  if($response===false||$status<200||$status>=300) throw new RuntimeException('ارسال پیامک ناموفق بود.'.($error!==''?' (transport error)':''),503);
 }
}
