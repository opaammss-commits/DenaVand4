<?php
declare(strict_types=1);

/**
 * Copy to config.php OUTSIDE public_html when possible.
 * Never commit real credentials or encryption keys.
 */
return [
    'app' => [
        'environment' => 'production',
        'base_url' => 'https://example.com',
        'timezone' => 'Asia/Tehran',
    ],
    'database' => [
        'host' => 'localhost',
        'name' => 'CHANGE_ME',
        'user' => 'CHANGE_ME',
        'password' => 'CHANGE_ME',
        'charset' => 'utf8mb4',
    ],
    'security' => [
        // Generate with: php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
        'app_key' => 'REPLACE_WITH_BASE64_32_BYTE_RANDOM_KEY',
        'session_ttl_seconds' => 86400,
        'admin_2fa_ttl_seconds' => 300,
        // Set ONLY for first-owner setup: hash('sha256', a random 32+ character secret).
        // Remove this key immediately after creating the first owner.
        'owner_bootstrap_token_hash' => '',
    ],
    'sms' => [
        'provider' => 'disabled', // Set to ippanel_pattern only after prerequisites are deployed
        'api_url' => '',
        'api_key' => '', // Enter privately in server config.php; never commit
        'sender' => '+983000505', // Owner-confirmed active IPPanel sender line
        'pattern_code' => 'fmtpjg7lhgyc996', // Approved DENAVAND OTP pattern
        'enabled' => false, // Keep disabled until owner-approved live verification
    ],
];
