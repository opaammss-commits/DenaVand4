<?php
declare(strict_types=1);

namespace Denavand\Auth;

use RuntimeException;

final class JsonHttpSmsProvider implements SmsProviderInterface
{
    public function __construct(
        private string $endpoint,
        private string $apiKey,
        private string $sender
    ) {
        if (!filter_var($endpoint, FILTER_VALIDATE_URL) || strtolower((string) parse_url($endpoint, PHP_URL_SCHEME)) !== 'https') {
            throw new RuntimeException('SMS provider must use a valid HTTPS endpoint.');
        }
        if ($apiKey === '' || $sender === '') {
            throw new RuntimeException('SMS provider credentials are not configured.');
        }
    }

    public function send(string $mobile, string $message, array $templateParams = []): void
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for SMS delivery.');
        }
        $body = json_encode(['to' => $mobile, 'sender' => $this->sender, 'message' => $message], JSON_UNESCAPED_UNICODE);
        if (!is_string($body)) throw new RuntimeException('Could not encode SMS request.');
        $ch = curl_init($this->endpoint);
        if ($ch === false) throw new RuntimeException('Could not initialize SMS transport.');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $this->apiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if (!is_string($response) || $status < 200 || $status >= 300) {
            throw new RuntimeException('SMS provider delivery failed (' . $status . '). ' . substr($error, 0, 120));
        }
        $decoded = json_decode($response, true);
        if (is_array($decoded) && array_key_exists('success', $decoded) && $decoded['success'] !== true) {
            throw new RuntimeException('SMS provider rejected the delivery request.');
        }
    }
}
