<?php
declare(strict_types=1);
use Denavand\Core\Database; use Denavand\Core\Http;
require_once __DIR__.'/LaserCalc/autoload.php';
spl_autoload_register(static function(string $class):void{$prefix='Denavand\\';if(!str_starts_with($class,$prefix))return;$relative=substr($class,strlen($prefix));$file=__DIR__.'/'.str_replace('\\',DIRECTORY_SEPARATOR,$relative).'.php';if(is_file($file))require_once $file;});
if(PHP_VERSION_ID<80200){http_response_code(503);exit('PHP 8.2 or newer is required.');}
if(!extension_loaded('pdo_mysql')){http_response_code(503);exit('pdo_mysql extension is required.');}
$isHttps=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||((string)($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https');
if(PHP_SAPI!=='cli' && !$isHttps && (getenv('DENAVAND_ALLOW_INSECURE_LOCAL')?:'0')!=='1'){http_response_code(400);exit('HTTPS is required.');}
header('Referrer-Policy: strict-origin-when-cross-origin');header('X-Frame-Options: DENY');header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
$pdo=Database::connect();
