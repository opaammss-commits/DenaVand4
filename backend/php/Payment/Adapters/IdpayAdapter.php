<?php
declare(strict_types=1);

namespace Denavand\Payment\Adapters;

/**
 * IDPay adapter skeleton (API integration not enabled yet).
 */
final class IdpayAdapter extends AbstractStubAdapter
{
    public function getProviderKey(): string
    {
        return 'idpay';
    }

    public function getMetadata(): array
    {
        return [
            'key' => 'idpay',
            'name' => 'آی‌دی‌پی (IDPay)',
            'region' => 'IR',
            'description' => 'درگاه پرداخت آی‌دی‌پی با پشتیبانی از محیط آزمایشی (Sandbox).',
            'supportsSandbox' => true,
            'supportsConnectionTest' => false,
            'allowedRedirectHosts' => ['idpay.ir'],
            'credentialFields' => [
                ['name' => 'api_key', 'label' => 'کلید API (X-API-KEY)', 'required' => true, 'secret' => true, 'placeholder' => 'کلید دریافتی از پنل پذیرنده'],
            ],
        ];
    }
}
