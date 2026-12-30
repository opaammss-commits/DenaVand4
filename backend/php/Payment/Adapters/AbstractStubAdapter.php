<?php
declare(strict_types=1);

namespace Denavand\Payment\Adapters;

use Denavand\Payment\PaymentGatewayInterface;

/**
 * Shared safe base adapter for Iranian PSP integrations.
 *
 * IMPORTANT: No fake HTTP responses and no simulated payment success.
 * Concrete provider adapters must override testConnection(), initiatePayment(),
 * and verifyCallback() once official provider credentials and server SDK/cURL
 * integration are configured.
 */
abstract class AbstractStubAdapter implements PaymentGatewayInterface
{
    public function validateCredentials(array $credentials, string $environment): array
    {
        $errors = [];
        $meta = $this->getMetadata();

        if (!in_array($environment, ['sandbox', 'production'], true)) {
            $errors['environment'] = 'محیط درگاه نامعتبر است.';
        }

        foreach ($meta['credentialFields'] as $field) {
            $name = $field['name'];
            $value = trim((string) ($credentials[$name] ?? ''));
            if (($field['required'] ?? false) && $value === '') {
                $errors[$name] = sprintf('فیلد «%s» الزامی است.', $field['label']);
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
        ];
    }

    public function testConnection(array $credentials, string $environment): array
    {
        $validation = $this->validateCredentials($credentials, $environment);
        if (!$validation['ok']) {
            return [
                'supported' => false,
                'ok' => false,
                'status' => 'unconfigured',
                'message' => 'تنظیمات ضروری درگاه هنوز کامل نشده است.',
            ];
        }

        return [
            'supported' => false,
            'ok' => false,
            'status' => 'disconnected',
            'message' => sprintf(
                'آداپتور «%s» هنوز به وب‌سرویس واقعی متصل نشده است؛ هیچ تست جعلی انجام نشد.',
                $this->getMetadata()['name']
            ),
        ];
    }

    public function initiatePayment(array $context, array $credentials, string $environment): array
    {
        return [
            'ok' => false,
            'gatewayStatusCode' => 'ADAPTER_NOT_CONNECTED',
            'errorMessage' => sprintf(
                'اتصال واقعی به درگاه «%s» هنوز روی سرور پیاده‌سازی نشده است.',
                $this->getMetadata()['name']
            ),
        ];
    }

    public function verifyCallback(
        array $transaction,
        array $callbackQuery,
        array $credentials,
        string $environment
    ): array {
        return [
            'verified' => false,
            'status' => 'failed',
            'gatewayStatusCode' => 'ADAPTER_NOT_CONNECTED',
            'errorMessage' => 'تأیید سروربه‌سرور برای این درگاه هنوز متصل نشده است.',
        ];
    }
}
