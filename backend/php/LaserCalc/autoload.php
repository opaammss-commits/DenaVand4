<?php
declare(strict_types=1);

/**
 * Composer-free PSR-4 autoloader for DENAVAND PHP backend modules.
 * Safe for standard shared hosting (PHP 8.2+, zero external dependencies).
 */
spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'Denavand\\LaserCalc\\' => __DIR__ . DIRECTORY_SEPARATOR,
        'Denavand\\Http\\' => dirname(__DIR__) . DIRECTORY_SEPARATOR . 'Http' . DIRECTORY_SEPARATOR,
    ];

    foreach ($prefixes as $prefix => $baseDir) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $relative = substr($class, strlen($prefix));
        $file = $baseDir . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
        return;
    }
});
