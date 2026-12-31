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
        if (trim($this->apiKey) === '') {
            throw new RuntimeException('IPPanel API key is not configured.');
        }
        if (!preg_match('/^\\+[1-9][0-9]{7,14}$/', $this->sender)) {
            throw new RuntimeException('IPPanel sender must be an assigned E.164 number.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{6,100}$/', $this->patternCode)) {
            throw new RuntimeException('IPPanel approved pattern code is invalid.');
        }
    }

    public function send(string $mobile, string $message, array $templateParams = []): void
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for IPPanel SMS delivery.');
        }
        $recipient = self::toE164($mobile);
        $code = $templateParams['code'] ?? null;
        if (!is_string($code) || !preg_match('/^[0-9]{6}$/', $code)) {
            throw new RuntimeException('IPPanel OTP pattern requires a six-digit code parameter.');
        }

        $body = json_encode([
            'sending_type' => 'pattern',
            'from_number' => $this->sender,
            'code' => $this->patternCode,
            'recipients' => [$recipient],
            'params' => ['code' => $code],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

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
            throw new RuntimeException('IPPanel SMS request failed with HTTP status ' . $status . '.');
        }
        try {
            $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        } catch (\\JsonException $e) {
            throw new RuntimeException('IPPanel returned an invalid response.', 0, $e);
        }
        if (!is_array($decoded)
            || ($decoded['meta']['status'] ?? false) !== true
            || empty($decoded['data']['message_outbox_ids'])
        ) {
            throw new RuntimeException('IPPanel did not confirm SMS delivery request acceptance.');
        }
    }

    private static function toE164(string $mobile): string
    {
        $mobile = preg_replace('/[\\s\\-()]+/', '', trim($mobile)) ?? '';
        if (str_starts_with($mobile, '+98')) {
            $mobile = '0' . substr($mobile, 3);
        } elseif (str_starts_with($mobile, '0098')) {
            $mobile = '0' . substr($mobile, 4);
        } elseif (str_starts_with($mobile, '98')) {
            $mobile = '0' . substr($mobile, 2);
        }
        if (!preg_match('/^09[0-9]{9}$/', $mobile)) {
            throw new RuntimeException('IPPanel recipient mobile number is invalid.');
        }
        return '+98' . substr($mobile, 1);
    }
}
