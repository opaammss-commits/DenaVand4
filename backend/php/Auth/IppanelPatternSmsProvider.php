<?php
declare(strict_types=1);

namespace Denavand\Auth;

use JsonException;
use RuntimeException;

final class IppanelPatternSmsProvider implements SmsProviderInterface
{
    private const ENDPOINT = 'https://edge.ippanel.com/v1/api/send';

    public function __construct(
        private string $apiKey,
        private string $sender,
        private string $patternCode
    ) {
        if (trim($this->apiKey) === '' || !preg_match('/^\+[1-9][0-9]{7,14}$/', $this->sender)
            || !preg_match('/^[A-Za-z0-9_-]{6,100}$/', $this->patternCode)) {
            throw new RuntimeException('IPPanel credentials, assigned sender, or approved pattern code are invalid.');
        }
    }

    public function send(string $mobile, string $message): void
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for IPPanel SMS delivery.');
        }

        $payload = self::buildPayload($mobile, $message, $this->sender, $this->patternCode);
        try {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Could not encode IPPanel request.', 0, $e);
        }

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
            throw new RuntimeException('IPPanel SMS delivery request failed (HTTP ' . $status . ').');
        }
        try {
            $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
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
        if (!preg_match('/(?:^|\D)([0-9]{6})(?:\D|$)/', $message, $matches)) {
            throw new RuntimeException('Generated OTP message does not contain a six-digit code.');
        }
        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $sender)
            || !preg_match('/^[A-Za-z0-9_-]{6,100}$/', $patternCode)) {
            throw new RuntimeException('IPPanel sender or pattern code is invalid.');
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
