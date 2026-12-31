<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/autoload.php';

use Denavand\Auth\AuthService;

$valid = [
    ['+989121234567', '09121234567'],
    ['00989121234567', '09121234567'],
    ['989121234567', '09121234567'],
    ['09121234567', '09121234567'],
];
foreach ($valid as [$input, $expected]) {
    if (AuthService::normalizeMobile($input) !== $expected) {
        throw new RuntimeException('Mobile normalization smoke test failed.');
    }
}

foreach (['123', '02123456789', '0912123456', 'abcdefghijk'] as $invalid) {
    try {
        AuthService::normalizeMobile($invalid);
        throw new RuntimeException('Invalid mobile number was accepted.');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'Invalid mobile number was accepted.') throw $e;
    }
}

echo "Auth validation smoke tests passed.\n";


use Denavand\\Auth\\IppanelPatternSmsProvider;

$payload = IppanelPatternSmsProvider::buildPayload(
    '09121234567',
    'کد تأیید دِناوند: 482731 — اعتبار: ۵ دقیقه',
    '+983000505',
    'fmtpjg7lhgyc996'
);
if (($payload['sending_type'] ?? null) !== 'pattern'
    || ($payload['recipients'][0] ?? null) !== '+989121234567'
    || ($payload['params']['code'] ?? null) !== '482731'
    || ($payload['code'] ?? null) !== 'fmtpjg7lhgyc996') {
    throw new RuntimeException('IPPanel pattern payload test failed.');
}

try {
    IppanelPatternSmsProvider::buildPayload(
        '09121234567',
        'کد تأیید دِناوند: 123 — اعتبار: پنج دقیقه',
        '+983000505',
        'fmtpjg7lhgyc996'
    );
    throw new RuntimeException('Invalid IPPanel OTP message was accepted.');
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'Invalid IPPanel OTP message was accepted.') throw $e;
}

echo "IPPanel pattern payload tests passed.\\n";
