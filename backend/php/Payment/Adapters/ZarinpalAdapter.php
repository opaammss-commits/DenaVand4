<?php
declare(strict_types=1);

namespace Denavand\Payment\Adapters;

/**
 * Zarinpal adapter skeleton (API integration not enabled yet).
 */
final class ZarinpalAdapter extends AbstractStubAdapter
{
    public function getProviderKey(): string
    {
        return 'zarinpal';
    }

    public function getMetadata(): array
    {
        return [
            'key' => 'zarinpal',
            'name' => 'زرین‌پال (Zarinpal)',
            'region' => 'IR',
            'description' => 'درگاه پرداخت واسط محبوب ایران — آماده اتصال به API رسمی پس از دریافت مرچنت کد.',
            'supportsSandbox' => true,
            'supportsConnectionTest' => false,
            'allowedRedirectHosts' => ['payment.zarinpal.com', 'sandbox.zarinpal.com'],
            'credentialFields' => [
                ['name' => 'merchant_id', 'label' => 'کد پذیرنده (Merchant ID)', 'required' => true, 'secret' => true, 'placeholder' => 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx'],
                ['name' => 'access_token', 'label' => 'توکن دسترسی (اختیاری)', 'required' => false, 'secret' => true, 'placeholder' => 'در صورت نیاز برای سرویس‌های تکمیلی'],
            ],
        ];
    }
}
