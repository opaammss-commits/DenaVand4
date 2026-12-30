<?php
declare(strict_types=1);

namespace Denavand\Payment\Adapters;

/**
 * Zibal adapter skeleton (API integration not enabled yet).
 */
final class ZibalAdapter extends AbstractStubAdapter
{
    public function getProviderKey(): string
    {
        return 'zibal';
    }

    public function getMetadata(): array
    {
        return [
            'key' => 'zibal',
            'name' => 'زیبال (Zibal)',
            'region' => 'IR',
            'description' => 'درگاه پرداخت آنلاین زیبال — آماده اتصال سروربه‌سرور به وب‌سرویس رسمی.',
            'supportsSandbox' => true,
            'supportsConnectionTest' => false,
            'allowedRedirectHosts' => ['gateway.zibal.ir'],
            'credentialFields' => [
                ['name' => 'merchant_id', 'label' => 'شناسه پذیرنده (Merchant)', 'required' => true, 'secret' => true, 'placeholder' => 'zibal / merchant key'],
            ],
        ];
    }
}
