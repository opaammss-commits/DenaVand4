<?php
declare(strict_types=1);

namespace Denavand\Payment\Adapters;

/**
 * Parsian E-Commerce (PEC) direct PSP adapter skeleton.
 */
final class ParsianAdapter extends AbstractStubAdapter
{
    public function getProviderKey(): string
    {
        return 'parsian';
    }

    public function getMetadata(): array
    {
        return [
            'key' => 'parsian',
            'name' => 'تجارت الکترونیک پارسیان (PEC)',
            'region' => 'IR',
            'description' => 'درگاه مستقیم شاپرکی پارسیان.',
            'supportsSandbox' => false,
            'supportsConnectionTest' => false,
            'allowedRedirectHosts' => ['pec.shaparak.ir'],
            'credentialFields' => [
                ['name' => 'pin_code', 'label' => 'پین پذیرنده (LoginAccount / PIN)', 'required' => true, 'secret' => true, 'placeholder' => 'PIN محرمانه پارسیان'],
            ],
        ];
    }
}
