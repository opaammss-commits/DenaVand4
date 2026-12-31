<?php
declare(strict_types=1);

namespace Denavand\\Auth;

use RuntimeException;

final class IppanelPatternSmsProvider implements SmsProviderInterface
{
    private const ENDPOINT = 'https://edge.ippanel.com/v1/api/send';

    public function __construct(
        private string $apiKey,
        private string $sender,
        private string $patternCode
    ) {
        if (trim($apiKey) === '' || trim($patternCode) === '') {
            throw new RuntimeException('IPPanel API key and approved pattern code are required.');
        }
        if (!preg_match('/^\\+[1-9][0-9]{7,14}$/', $sender)) {
            throw new RuntimeException('IPPanel sender must be an E.164 number assigned to the account.');
        }
    }

    public function send(string $mobile, string $message): void
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for IPPanel SMS delivery.');
        }

        $payload = self::buildPayload($mobile, $message, $this->sender, $this->patternCode);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $ch = curl_init(self::ENDPOINT);
        if ($ch === false) {
            throw new RuntimeException('Could not initialize IPPanel transport.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Authorization: ' . $this->apiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($response) || $status < 200 || $status >= 300) {
            // Do not include response bodies or credentials in exceptions/logs.
            throw new RuntimeException('IPPanel SMS delivery request failed (HTTP ' . $status . ').');
        }

        try {
            $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        } catch (\\JsonException $e) {
            throw new RuntimeException('IPPanel returned an invalid response.', 0, $e);
        }

        if (!is_array($decoded) || ($decoded['meta']['status'] ?? false) !== true
            || empty($decoded['data']['message_outbox_ids'])) {
            throw new RuntimeException('IPPanel did not confirm SMS acceptance.');
        }
    }

    /** @return array<string,mixed> */
    public static function buildPayload(string $mobile, string $message, string $sender, string $patternCode): array
    {
        if (!preg_match('/^09[0-9]{9}$/', $mobile)) {
            throw new RuntimeException('Recipient mobile number is invalid.');
        }
        if (!preg_match('/(?:^|\\D)([0-9]{6})(?:\\D|$)/', $message, $matches)) {
            throw new RuntimeException('Generated OTP message does not contain a six-digit code.');
        }

        return [
            'sending_type' => 'pattern',
            'from_number' => $sender,
            'code' => $patternCode,
            'recipients' => ['+98' . substr($mobile, 1)],
            'params' => ['code' => $matches[1]],
        ];
    }
}
