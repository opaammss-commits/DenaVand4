<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/autoload.php';

use Denavand\Auth\IppanelPatternSmsProvider;

$payload = IppanelPatternSmsProvider::buildPayload(
    '09121234567',
    'کد تأیید دِناوند: 482691 — اعتبار: ۵ دقیقه',
    '+983000505',
    'approved-pattern-code'
);

$expected = [
    'sending_type' => 'pattern',
    'from_number' => '+983000505',
    'code' => 'approved-pattern-code',
    'recipients' => ['+989121234567'],
    'params' => ['code' => '482691'],
];
if ($payload !== $expected) {
    throw new RuntimeException('IPPanel pattern payload does not match the documented API contract.');
}

$invalidInputs = [
    ['0912123456', 'کد: 482691'],
    ['09121234567', 'کد: 12345'],
    ['09121234567', 'کد: 1234567'],
];
foreach ($invalidInputs as [$mobile, $message]) {
    $rejected = false;
    try {
        IppanelPatternSmsProvider::buildPayload($mobile, $message, '+983000505', 'approved-pattern-code');
    } catch (RuntimeException) {
        $rejected = true;
    }
    if (!$rejected) {
        throw new RuntimeException('Invalid IPPanel payload input was accepted.');
    }
}

echo "IPPanel pattern SMS tests passed.\n";
