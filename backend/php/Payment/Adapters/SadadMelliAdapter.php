<?php
declare(strict_types=1);

namespace Denavand\Payment\Adapters;

/**
 * Sadad (Bank Melli Iran) direct PSP adapter skeleton.
 */
final class SadadMelliAdapter extends AbstractStubAdapter
{
    public function getProviderKey(): string
    {
        return 'sadad_melli';
    }

    public function getMetadata(): array
    {
        return [
            'key' => 'sadad_melli',
            'name' => 'سداد / بانک ملی',
            'region' => 'IR',
            'description' => 'درگاه مستقیم شاپرکی سداد (بانک ملی ایران).',
            'supportsSandbox' => false,
            'supportsConnectionTest' => false,
            'allowedRedirectHosts' => ['sadad.shaparak.ir'],
            'credentialFields' => [
                ['name' => 'merchant_id', 'label' => 'شماره پذیرنده (Merchant ID)', 'required' => true, 'secret' => true, 'placeholder' => 'Merchant ID'],
                ['name' => 'terminal_id', 'label' => 'شماره ترمینال (Terminal ID)', 'required' => true, 'secret' => false, 'placeholder' => 'Terminal ID'],
                ['name' => 'terminal_key', 'label' => 'کلید ترمینال (Terminal Key)', 'required' => true, 'secret' => true, 'placeholder' => 'کلید محرمانه سداد'],
            ],
        ];
    }
}
