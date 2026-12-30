<?php
declare(strict_types=1);

namespace Denavand\Payment\Adapters;

/**
 * Saman Electronic Payment (SEP) direct PSP adapter skeleton.
 */
final class SamanSepAdapter extends AbstractStubAdapter
{
    public function getProviderKey(): string
    {
        return 'saman_sep';
    }

    public function getMetadata(): array
    {
        return [
            'key' => 'saman_sep',
            'name' => 'سپ / بانک سامان (SEP)',
            'region' => 'IR',
            'description' => 'درگاه مستقیم شاپرکی شرکت پرداخت الکترونیک سامان.',
            'supportsSandbox' => false,
            'supportsConnectionTest' => false,
            'allowedRedirectHosts' => ['sep.shaparak.ir'],
            'credentialFields' => [
                ['name' => 'terminal_id', 'label' => 'شماره ترمینال (Terminal ID)', 'required' => true, 'secret' => false, 'placeholder' => 'شماره پایانه بانکی'],
                ['name' => 'merchant_code', 'label' => 'کد پذیرنده (اختیاری)', 'required' => false, 'secret' => true, 'placeholder' => 'کد پذیرنده سامان'],
            ],
        ];
    }
}
