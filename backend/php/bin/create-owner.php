<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){fwrite(STDERR,"CLI only.\n");exit(1);}
require_once dirname(__DIR__).'/backend/php/bootstrap.php';
$exists=(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='owner'")->fetchColumn();
if($exists>0){fwrite(STDERR,"An owner account already exists. Refusing to create another.\n");exit(1);}
$mobile=trim((string)readline("Owner mobile (09xxxxxxxxx): "));
if(!preg_match('/^09[0-9]{9}$/',$mobile)){fwrite(STDERR,"Invalid Iranian mobile.\n");exit(1);}
$prompt="Owner password (8-128 chars, letters and digits): ";
fwrite(STDOUT,$prompt);
if(function_exists('shell_exec')) @shell_exec('stty -echo');
$password=trim((string)fgets(STDIN));
if(function_exists('shell_exec')) @shell_exec('stty echo');
fwrite(STDOUT,"\n");
if(strlen($password)<8||strlen($password)>128||!preg_match('/[A-Za-z\x{0600}-\x{06FF}]/u',$password)||!preg_match('/[0-9]/',$password)){fwrite(STDERR,"Password policy not met.\n");exit(1);}
$q=$pdo->prepare("INSERT INTO users(mobile,password_hash,role,phone_verified,status,created_at,updated_at) VALUES(?,?,'owner',1,'active',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$q->execute([$mobile,password_hash($password,PASSWORD_DEFAULT)]);
fwrite(STDOUT,"Owner account created. SMS 2FA is required on every admin login.\n");
