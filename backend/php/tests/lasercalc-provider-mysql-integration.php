<?php
declare(strict_types=1);

use Denavand\LaserCalc\AuditLogger;
use Denavand\LaserCalc\DenavandDataProvider;
use Denavand\LaserCalc\FileVaultService;
use Denavand\LaserCalc\SettingsRepository;
use Denavand\LaserCalc\SyncEngineService;

require_once __DIR__ . '/../autoload.php';
$pdo=new PDO('mysql:host='.getenv('DB_HOST').';dbname='.getenv('DB_NAME').';charset=utf8mb4',(string)getenv('DB_USER'),(string)getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$ids=['lc-provider-a','lc-provider-b'];
$deviceIds=[];
$fileUid='lcfile_'.str_repeat('a',24);
$storedName=str_repeat('b',40).'.jpg';
$storageDir=sys_get_temp_dir().'/denavand-lc-file-test-'.bin2hex(random_bytes(6));
$storedPath=$storageDir.DIRECTORY_SEPARATOR.$storedName;
try{
    $insert=$pdo->prepare('INSERT INTO products(id,code,slug,title,category_id,price_toman,stock,is_available,ready_to_ship,gallery_json,colors_json,sizes_json,size_prices_json,collections_json) VALUES(?,?,?,?,?,123456,7,1,1,JSON_ARRAY(),JSON_ARRAY(),JSON_ARRAY(),JSON_OBJECT(),JSON_ARRAY())');
    foreach($ids as $i=>$id)$insert->execute([$id,'LC-'.strtoupper(substr($id,-1)),$id,'محصول تست LaserCalc '.($i+1),'wall-art']);
    $pdo->prepare("INSERT INTO customers(mobile,display_name,email,city,province) VALUES('09129990001','مشتری آزمایشی','private@example.test','قوچان','خراسان رضوی')")->execute();
    $provider=new DenavandDataProvider($pdo);
    $page1=$provider->products(null,1);
    if(count($page1['items']??[])!==1||empty($page1['nextCursor']))throw new RuntimeException('LaserCalc product cursor pagination failed.');
    $product=$page1['items'][0];
    if(isset($product['price_toman'])||isset($product['salePrice'])||isset($product['oldPrice']))throw new RuntimeException('LaserCalc product feed exposed DENAVAND selling price.');
    $page2=$provider->products($page1['nextCursor'],1);
    if(count($page2['items']??[])!==1||$page2['items'][0]['id']===$product['id'])throw new RuntimeException('LaserCalc product cursor repeated or skipped a product.');
    $customer=$provider->customers(null,100)['items'][0]??null;
    if(!$customer)throw new RuntimeException('LaserCalc customer feed returned no data.');
    $safe=SyncEngineService::minimizeCustomerForWorkshop($customer+['password'=>'secret','email'=>'private@example.test','otp'=>'123456']);
    if(isset($safe['password'])||isset($safe['email'])||isset($safe['otp'])||!isset($safe['phoneForShipping']))throw new RuntimeException('LaserCalc customer minimization failed.');
    $sales=$provider->salesSummary();
    if(!array_key_exists('confirmedRevenueToman',$sales)||!array_key_exists('paidOrderCount',$sales))throw new RuntimeException('DENAVAND sales summary provider failed.');

    $deviceInsert=$pdo->prepare("INSERT INTO integration_devices(device_uid,device_name,status) VALUES(?,?,'active')");
    $deviceInsert->execute(['lcfile-device-a','File access test A']);$deviceIds[]=(int)$pdo->lastInsertId();
    $deviceInsert->execute(['lcfile-device-b','File access test B']);$deviceIds[]=(int)$pdo->lastInsertId();
    if(!mkdir($storageDir,0750,true))throw new RuntimeException('Could not create private file test directory.');
    $fileBytes='private-test-file';
    if(file_put_contents($storedPath,$fileBytes)!==strlen($fileBytes))throw new RuntimeException('Could not create private test file.');
    $fileInsert=$pdo->prepare('INSERT INTO integration_files(file_uid,device_id,entity_type,entity_id,original_name,stored_name,extension,mime_type,size_bytes,sha256_hash,is_private) VALUES(?,?,"workshop","test-workshop","test.jpg",?,"jpg","image/jpeg",?,?,1)');
    $fileInsert->execute([$fileUid,$deviceIds[0],$storedName,strlen($fileBytes),hash('sha256',$fileBytes)]);
    $audit=new AuditLogger($pdo);
    $vault=new FileVaultService($pdo,new SettingsRepository($pdo,$audit),$audit,$storageDir);
    $authorized=$vault->resolveDownload($fileUid,$deviceIds[0],null,'127.0.0.1');
    if(($authorized['absolutePath']??'')!==$storedPath)throw new RuntimeException('Owning device could not download its private file.');
    try{$vault->resolveDownload($fileUid,$deviceIds[1],null,'127.0.0.1');throw new RuntimeException('Cross-device private file access was allowed.');}
    catch(RuntimeException $e){if((int)$e->getCode()!==404)throw $e;}
    try{$vault->resolveDownload($fileUid,null,null,'127.0.0.1');throw new RuntimeException('Unauthenticated private file access was allowed.');}
    catch(RuntimeException $e){if((int)$e->getCode()!==403)throw $e;}
}finally{
    $pdo->prepare('DELETE FROM integration_files WHERE file_uid=?')->execute([$fileUid]);
    if(is_file($storedPath))@unlink($storedPath);
    if(is_dir($storageDir))@rmdir($storageDir);
    if($deviceIds){$placeholders=implode(',',array_fill(0,count($deviceIds),'?'));$pdo->prepare("DELETE FROM integration_devices WHERE id IN ($placeholders)")->execute($deviceIds);}
    $pdo->exec("DELETE FROM customers WHERE mobile='09129990001'");
    $pdo->exec("DELETE FROM products WHERE id IN ('lc-provider-a','lc-provider-b')");
}
echo "LaserCalc provider pagination, price isolation, customer minimization and private file ownership tests passed.\\n";
