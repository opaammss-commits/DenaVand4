<?php
declare(strict_types=1);

namespace Denavand\\Auth;

interface SmsProviderInterface
{
    /** Must throw when delivery is not confirmed by the provider. */
    public function send(string $mobile, string $message, array $templateParams = []): void;
}
