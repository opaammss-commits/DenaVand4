<?php
declare(strict_types=1);

namespace Denavand\Payment\Adapters;

/**
 * Behpardakht Mellat direct PSP adapter skeleton.
 */
final class MellatBehpardakhtAdapter extends AbstractStubAdapter
{
    public function getProviderKey(): string
    {
        return 'mellat_behpardakht';
    }

    public function getMetadata(): array
    {
        return [
            'key' => 'mellat_behpardakht',
            'name' => 'به‌پرداخت ملت',
            'region' => 'IR',
            'description' => 'درگاه مستقیم شاپرکی بانک ملت (Behpardakht Mellat).',
            'supportsSandbox' => false,
            'supportsConnectionTest' => false,
            'allowedRedirectHosts' => ['bpm.shaparak.ir'],
            'credentialFields' => [
                ['name' => 'terminal_id', 'label' => 'شماره ترمینال', 'required' => true, 'secret' => false, 'placeholder' => 'Terminal ID'],
                ['name' => 'username', 'label' => 'نام کاربری وب‌سرویس', 'required' => true, 'secret' => true, 'placeholder' => 'UserName'],
                ['name' => 'password', 'label' => 'رمز عبور وب‌سرویس', 'required' => true, 'secret' => true, 'placeholder' => 'UserPassword'],
            ],
        ];
    }
}
