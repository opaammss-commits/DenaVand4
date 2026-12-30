<?php
declare(strict_types=1);

namespace Denavand\LaserCalc;

use RuntimeException;

/**
 * Cryptographic, sanitization, and redaction utilities for DENAVAND × LaserCalc.
 * Zero Composer dependencies — uses native PHP 8.2+ random_bytes/hash_hmac/hash_equals.
 */
final class SecurityHelper
{
    private const PAIRING_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** @var array<int, string> */
    private const REDACTED_KEY_FRAGMENTS = [
        'password',
        'passwd',
        'pass_hash',
        'token',
        'secret',
        'otp',
        'authorization',
        'api_key',
        'apikey',
        'pin',
        'cookie',
        'credential',
        'private_key',
        'bearer',
        'refresh',
        'pairing_code',
    ];

    private string $pepper;

    public function __construct(?string $base64Pepper = null)
    {
        $raw = $base64Pepper ?? (string) (getenv('DENAVAND_LASERCALC_TOKEN_PEPPER') ?: '');
        $decoded = $raw !== '' ? base64_decode($raw, true) : false;

        if ($decoded === false || strlen($decoded) < 32) {
            throw new RuntimeException(
                'Server env DENAVAND_LASERCALC_TOKEN_PEPPER must be a base64-encoded value of at least 32 random bytes.'
            );
        }

        $this->pepper = $decoded;
    }

    /**
     * Produces a deterministic 64-char hex HMAC-SHA256 hash using the server pepper.
     */
    public function hashSecret(string $value): string
    {
        return hash_hmac('sha256', $value, $this->pepper);
    }

    public function verifyHash(string $plainValue, string $storedHash): bool
    {
        return hash_equals($storedHash, $this->hashSecret($plainValue));
    }

    /**
     * Generates a human-friendly, cryptographically random pairing code (e.g. DNV-X7K9-M4P2).
     * Excludes ambiguous characters (0/O, 1/I).
     */
    public static function generatePairingCode(): string
    {
        $alphabetLen = strlen(self::PAIRING_ALPHABET);
        $chars = '';
        for ($i = 0; $i < 8; $i++) {
            $chars .= self::PAIRING_ALPHABET[random_int(0, $alphabetLen - 1)];
        }
        return 'DNV-' . substr($chars, 0, 4) . '-' . substr($chars, 4, 4);
    }

    /**
     * Normalizes user/desktop pairing code input prior to hashing.
     */
    public static function normalizePairingCode(string $input): string
    {
        $upper = strtoupper(trim($input));
        $clean = preg_replace('/[^A-Z0-9]/', '', $upper) ?? '';
        if (strlen($clean) === 11 && str_starts_with($clean, 'DNV')) {
            return 'DNV-' . substr($clean, 3, 4) . '-' . substr($clean, 7, 4);
        }
        if (strlen($clean) === 8) {
            return 'DNV-' . substr($clean, 0, 4) . '-' . substr($clean, 4, 4);
        }
        return $upper;
    }

    /**
     * Generates a prefixed cryptographically random opaque bearer token (256 bits entropy).
     */
    public static function generateOpaqueToken(string $prefix): string
    {
        $encoded = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        return $prefix . '_' . $encoded;
    }

    public static function generateUid(string $prefix): string
    {
        return $prefix . '_' . bin2hex(random_bytes(12));
    }

    /**
     * Recursively removes secrets, tokens, OTPs, and password fields before writing logs.
     *
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>|null
     */
    public static function redactForLog(?array $payload, int $depth = 0): ?array
    {
        if ($payload === null) {
            return null;
        }
        if ($depth > 5) {
            return ['_truncated' => true];
        }

        $safe = [];
        foreach ($payload as $key => $val) {
            $keyStr = (string) $key;
            $lower = strtolower($keyStr);
            $isSensitive = false;
            foreach (self::REDACTED_KEY_FRAGMENTS as $frag) {
                if (str_contains($lower, $frag)) {
                    $isSensitive = true;
                    break;
                }
            }

            if ($isSensitive) {
                $safe[$keyStr] = '[REDACTED]';
                continue;
            }

            if (is_array($val)) {
                $safe[$keyStr] = self::redactForLog($val, $depth + 1);
            } elseif (is_string($val)) {
                $safe[$keyStr] = mb_substr($val, 0, 300, 'UTF-8');
            } elseif (is_int($val) || is_float($val) || is_bool($val) || $val === null) {
                $safe[$keyStr] = $val;
            } else {
                $safe[$keyStr] = '[UNSERIALIZABLE]';
            }
        }
        return $safe;
    }

    public static function safeTruncate(string $value, int $maxLen = 300): string
    {
        $trimmed = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');
        return mb_substr($trimmed, 0, $maxLen, 'UTF-8');
    }

    public static function extractBearerToken(?string $authHeader): ?string
    {
        if (!is_string($authHeader)) {
            return null;
        }
        if (!preg_match('/^\s*Bearer\s+([A-Za-z0-9._\-]{20,256})\s*$/i', $authHeader, $m)) {
            return null;
        }
        return $m[1];
    }

    /**
     * Validates an external/client IP string safely.
     */
    public static function normalizeIp(?string $ip): ?string
    {
        if (!is_string($ip) || trim($ip) === '') {
            return null;
        }
        $clean = trim($ip);
        return filter_var($clean, FILTER_VALIDATE_IP) !== false ? $clean : null;
    }
}
