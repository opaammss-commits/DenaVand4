<?php
declare(strict_types=1);

// Configure this directory as the API document root, or route /api/* here.
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

try {
    $kernel = require dirname(__DIR__) . '/bootstrap.php';
    $kernel['router']->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
} catch (Throwable) {
    \Denavand\Http\Router::json(503, [
        'ok' => false,
        'code' => 'SERVICE_UNAVAILABLE',
        'message' => 'سرویس موقتاً در دسترس نیست.',
    ]);
}
