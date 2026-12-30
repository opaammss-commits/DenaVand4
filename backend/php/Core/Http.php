<?php
declare(strict_types=1);
namespace Denavand\Core;
final class Http {
 public static function json(int $status,array $data): never {
  http_response_code($status); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store, private'); header('X-Content-Type-Options: nosniff');
  echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE); exit;
 }
 public static function body(): array {
  $raw=file_get_contents('php://input'); if($raw===false||strlen($raw)>65536) self::json(413,['ok'=>false,'message'=>'درخواست نامعتبر یا بیش از حد بزرگ است.']);
  $data=json_decode($raw,true); if(!is_array($data)) self::json(400,['ok'=>false,'message'=>'بدنه JSON معتبر نیست.']); return $data;
 }
 public static function method(string $method): void { if(strtoupper($_SERVER['REQUEST_METHOD']??'GET')!==strtoupper($method)){header('Allow: '.$method);self::json(405,['ok'=>false,'message'=>'روش درخواست مجاز نیست.']);} }
 public static function csrf(?string $expectedHash): void {
  $origin=(string)($_SERVER['HTTP_ORIGIN']??''); $host=(string)($_SERVER['HTTP_HOST']??'');
  if($origin!=='' && strtolower((string)parse_url($origin,PHP_URL_HOST))!==strtolower(preg_replace('/:\\d+$/','',$host))) self::json(403,['ok'=>false,'message'=>'مبدأ درخواست مجاز نیست.']);
  $sent=(string)($_SERVER['HTTP_X_CSRF_TOKEN']??''); if($expectedHash===null||$sent===''||!hash_equals($expectedHash,hash('sha256',$sent))) self::json(403,['ok'=>false,'message'=>'اعتبارسنجی امنیتی درخواست ناموفق بود.']);
 }
}
