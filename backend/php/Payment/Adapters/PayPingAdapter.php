<?php
declare(strict_types=1);

namespace Denavand\Payment\Adapters;

/**
 * PayPing adapter skeleton (API integration not enabled yet).
 */
final class PayPingAdapter extends AbstractStubAdapter
{
    public function getProviderKey(): string
    {
        return 'payping';
    }

    public function getMetadata(): array
    {
        return [
            'key' => 'payping',
            'name' => 'پی‌پینگ (PayPing)',
            'region' => 'IR',
            'description' => 'درگاه پرداخت واسط پی‌پینگ — آماده اتصال پس از ثبت توکن.',
            'supportsSandbox' => false,
            'supportsConnectionTest' => false,
            'allowedRedirectHosts' => ['api.payping.ir'],
            'credentialFields' => [
                ['name' => 'api_token', 'label' => 'توکن دسترسی (Bearer Token)', 'required' => true, 'secret' => true, 'placeholder' => 'توکن محرمانه پی‌پینگ'],
            ],
        ];
    }
}
