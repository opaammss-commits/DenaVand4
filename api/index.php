<?php
declare(strict_types=1);
use Denavand\Core\Http; use Denavand\Auth\AuthService; use Denavand\Auth\SmsProvider; use Denavand\Auth\Rbac;
try {
 require_once dirname(__DIR__).'/backend/php/bootstrap.php';
 $auth=new AuthService($pdo,new SmsProvider());
 $path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/';$method=strtoupper($_SERVER['REQUEST_METHOD']??'GET');
 $cookie=(string)($_COOKIE['dnv_session']??'');$session=$auth->authenticate($cookie!==''?$cookie:null);
 $setSession=static function(array $result):void{ $secure=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off');setcookie('dnv_session',$result['token'],['expires'=>time()+604800,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);if(isset($result['csrfToken']))setcookie('dnv_csrf',$result['csrfToken'],['expires'=>time()+604800,'path'=>'/','secure'=>$secure,'httponly'=>false,'samesite'=>'Lax']);Http::json(200,array_diff_key($result,['token'=>true])); };
 if($path==='/api/auth/phone/request-otp'&&$method==='POST'){$b=Http::body();Http::json(200,['ok'=>true]+$auth->requestOtp((string)($b['mobile']??''),(string)($b['purpose']??'register'),(string)($_SERVER['REMOTE_ADDR']??'')));}
 if($path==='/api/auth/phone/verify-otp'&&$method==='POST'){$b=Http::body();Http::json(200,['ok'=>true]+$auth->checkOtp((string)($b['mobile']??''),(string)($b['otpCode']??$b['code']??''),(string)($b['purpose']??'register')));}
 if($path==='/api/auth/register'&&$method==='POST'){$b=Http::body();$setSession($auth->register($b));}
 if($path==='/api/auth/login'&&$method==='POST'){$b=Http::body();$r=$auth->login($b,(string)($_SERVER['REMOTE_ADDR']??''));if(!empty($r['requiresAdminOtp']))Http::json(200,['ok'=>true]+$r);$setSession($r);}
 if($path==='/api/auth/admin/verify-otp'&&$method==='POST'){$b=Http::body();$setSession($auth->verifyAdminOtp($b));}
 if($path==='/api/auth/password/reset'&&$method==='POST'){$b=Http::body();Http::json(200,['ok'=>true]+$auth->resetPassword($b));}
 if($path==='/api/auth/me'&&$method==='GET'){Http::json(200,['ok'=>true,'authenticated'=>(bool)$session,'user'=>$session['user']??null]);}
 if($path==='/api/admin/me'&&$method==='GET'){$admin=Rbac::requireAdmin($session);Http::json(200,['ok'=>true,'user'=>$admin,'permissions'=>Rbac::permissionsFor((string)$admin['role'])]);}
 if($path==='/api/auth/logout'&&$method==='POST'){if($session)Http::csrf($session['csrfHash']);$auth->logout($cookie?:null);setcookie('dnv_session','',['expires'=>1,'path'=>'/','secure'=>(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'),'httponly'=>true,'samesite'=>'Lax']);setcookie('dnv_csrf','',['expires'=>1,'path'=>'/','secure'=>(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'),'httponly'=>false,'samesite'=>'Lax']);Http::json(200,['ok'=>true]);}
 Http::json(404,['ok'=>false,'message'=>'مسیر API پیدا نشد.']);
} catch(InvalidArgumentException $e){Http::json(422,['ok'=>false,'message'=>$e->getMessage()]);}
catch(RuntimeException $e){$code=(int)$e->getCode();Http::json(in_array($code,[400,401,403,404,409,429,503],true)?$code:400,['ok'=>false,'message'=>$e->getMessage()]);}
catch(Throwable $e){error_log('DENAVAND API error: '.$e->getMessage());Http::json(500,['ok'=>false,'message'=>'خطای داخلی سرور.']);}
