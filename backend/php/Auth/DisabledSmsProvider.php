<?php
declare(strict_types=1);

namespace Denavand\\Auth;

use RuntimeException;

final class DisabledSmsProvider implements SmsProviderInterface
{
    public function send(string $mobile, string $message, array $templateParams = []): void
    {
        throw new RuntimeException('SMS delivery is disabled.');
    }
}
