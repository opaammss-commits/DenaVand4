<?php
declare(strict_types=1);

use Denavand\Payment\Adapters\ZibalAdapter;

require_once __DIR__ . '/../autoload.php';
$adapter=new ZibalAdapter();
$valid=$adapter->validateCredentials(['merchant_id'=>'zibal'],'sandbox');
if(!$valid['ok'])throw new RuntimeException('Zibal test merchant credential validation failed.');
$invalid=$adapter->validateCredentials(['merchant_id'=>"bad\nmerchant"],'sandbox');
if($invalid['ok'])throw new RuntimeException('Zibal merchant control characters were accepted.');
$badRequest=$adapter->initiatePayment(['amountIrr'=>0,'orderId'=>'TEST','callbackUrl'=>'https://example.test/callback'],['merchant_id'=>'zibal'],'sandbox');
if($badRequest['ok']||($badRequest['gatewayStatusCode']??'')!=='INVALID_PAYMENT_CONTEXT')throw new RuntimeException('Invalid Zibal payment context was not rejected before network access.');
$badCallback=$adapter->verifyCallback(['authority'=>'not-a-track-id'],[],['merchant_id'=>'zibal'],'sandbox');
if($badCallback['verified'])throw new RuntimeException('Invalid Zibal callback was accepted.');
$test=$adapter->testConnection(['merchant_id'=>'zibal'],'sandbox');
if($test['supported']||$test['ok'])throw new RuntimeException('Zibal connection test must not claim an unverified connection.');
echo "Zibal adapter validation and fail-closed tests passed.\\n";
