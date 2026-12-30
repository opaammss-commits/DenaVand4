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
