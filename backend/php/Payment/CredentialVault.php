<?php
declare(strict_types=1);

namespace Denavand\Payment;

use RuntimeException;

/**
 * Authenticated encryption-at-rest vault for payment gateway credentials (AES-256-GCM).
 *
 * Reads master key strictly from server environment variable `DENAVAND_PAYMENT_ENCRYPTION_KEY`
 * (base64-encoded 32 random bytes). Never hardcode keys in source code.
 */
final class CredentialVault
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;
    private const FORMAT_PREFIX = 'enc:v1:';

    private string $key;

    public function __construct(?string $base64Key = null)
    {
        $rawEnv = $base64Key ?? (getenv('DENAVAND_PAYMENT_ENCRYPTION_KEY') ?: '');
        $decoded = base64_decode($rawEnv, true);

        if ($decoded === false || strlen($decoded) !== 32) {
            throw new RuntimeException(
                'Server encryption key DENAVAND_PAYMENT_ENCRYPTION_KEY must be a base64-encoded 32-byte value.'
            );
        }

        $this->key = $decoded;
    }

    /**
     * @param array<string, string> $credentials
     */
    public function encrypt(array $credentials): string
    {
        $plaintext = json_encode($credentials, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            'denavand-payment-credentials-v1',
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new RuntimeException('Failed to encrypt payment gateway credentials.');
        }

        return self::FORMAT_PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * @return array<string, string>
     */
    public function decrypt(?string $payload): array
    {
        if ($payload === null || $payload === '') {
            return [];
        }

        if (!str_starts_with($payload, self::FORMAT_PREFIX)) {
            throw new RuntimeException('Unsupported credential payload format.');
        }

        $blob = base64_decode(substr($payload, strlen(self::FORMAT_PREFIX)), true);
        if ($blob === false || strlen($blob) <= self::IV_LENGTH + self::TAG_LENGTH) {
            throw new RuntimeException('Corrupted encrypted credential payload.');
        }

        $iv = substr($blob, 0, self::IV_LENGTH);
        $tag = substr($blob, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($blob, self::IV_LENGTH + self::TAG_LENGTH);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            'denavand-payment-credentials-v1'
        );

        if ($plaintext === false) {
            throw new RuntimeException('Unable to decrypt payment gateway credentials.');
        }

        $decoded = json_decode($plaintext, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return [];
        }

        $clean = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $clean[$k] = (string) $v;
            }
        }
        return $clean;
    }

    /**
     * Builds a safe non-secret summary suitable for sending to the Admin UI.
     *
     * @param array<string, string> $credentials
     * @param array<int, array{name: string, label: string, required: bool, secret: bool}> $schema
     * @return array<string, array{hasValue: bool, masked: string}>
     */
    public static function buildMaskedMeta(array $credentials, array $schema): array
    {
        $meta = [];
        foreach ($schema as $field) {
            $name = $field['name'];
            $value = trim((string) ($credentials[$name] ?? ''));
            if ($value === '') {
                $meta[$name] = ['hasValue' => false, 'masked' => ''];
                continue;
            }
            $meta[$name] = [
                'hasValue' => true,
                'masked' => self::maskSecret($value, (bool) ($field['secret'] ?? true)),
            ];
        }
        return $meta;
    }

    private static function maskSecret(string $value, bool $isSecret): string
    {
        $len = strlen($value);
        if (!$isSecret && $len <= 6) {
            return $value;
        }
        if ($len <= 4) {
            return str_repeat('•', 4);
        }
        return '••••' . substr($value, -4);
    }
}
