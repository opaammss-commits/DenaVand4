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
        // Separate key for AES-256-GCM gateway credential encryption.
        'payment_encryption_key' => 'REPLACE_WITH_ANOTHER_BASE64_32_BYTE_RANDOM_KEY',
        // Separate 32+ byte random pepper for LaserCalc device tokens and pairing codes.
        'lasercalc_token_pepper' => 'REPLACE_WITH_A_THIRD_BASE64_32_BYTE_RANDOM_KEY',
        'session_ttl_seconds' => 86400,
        'admin_2fa_ttl_seconds' => 300,
    ],
    'storage' => [
        // Absolute writable directory OUTSIDE public_html for private LaserCalc uploads.
        'lasercalc_dir' => '/home/USERNAME/private/denavand-lasercalc',
    ],
    'media' => [
        // Absolute path inside the public web root, e.g. /home/account/public_html/uploads/products
        'product_upload_dir' => '/ABSOLUTE/PATH/TO/public_html/uploads/products',
        'product_public_path' => '/uploads/products',
    ],
    'storage' => [
        // Must be outside public_html; create this directory and restrict access to the PHP account.
        'lasercalc_dir' => '/home/USERNAME/private/denavand-lasercalc',
    ],
    'sms' => [
        'provider' => 'disabled', // Set to generic_json for a provider accepting {to,sender,message} JSON
        'api_url' => '',
        'api_key' => '',
        'sender' => '',
        'enabled' => false, // Must remain false until real provider credentials and endpoint are configured
    ],
];
