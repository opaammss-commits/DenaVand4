<?php
declare(strict_types=1);

namespace Denavand\Auth;

use RuntimeException;

final class DisabledSmsProvider implements SmsProviderInterface
{
    public function send(string $mobile, string $message): void
    {
        throw new RuntimeException('سرویس پیامک هنوز پیکربندی نشده است.', 503);
    }
}
