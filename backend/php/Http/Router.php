<?php
declare(strict_types=1);

namespace Denavand\Http;

use RuntimeException;
use Throwable;

final class Router
{
    /** @var array<int,array{method:string,pattern:string,handler:callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        if (!str_starts_with($pattern, '/') || str_contains($pattern, '..')) {
            throw new RuntimeException('Invalid route pattern.');
        }
        $this->routes[] = ['method' => strtoupper($method), 'pattern' => $pattern, 'handler' => $handler];
    }

    public function dispatch(string $method, string $uri): void
    {
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path)) {
            self::json(400, ['ok' => false, 'code' => 'INVALID_REQUEST']);
            return;
        }
        $method = strtoupper($method);
        foreach ($this->routes as $route) {
            $names = [];
            $regex = preg_replace_callback('/\{([a-zA-Z][a-zA-Z0-9_]*)\}/', static function (array $m) use (&$names): string {
                $names[] = $m[1];
                return '([^/]+)';
            }, $route['pattern']);
            if ($method !== $route['method'] || !preg_match('#^' . $regex . '$#D', $path, $matches)) {
                continue;
            }
            array_shift($matches);
            $params = [];
            foreach ($names as $i => $name) {
                $params[$name] = rawurldecode($matches[$i]);
            }
            try {
                ($route['handler'])($params);
            } catch (Throwable) {
                self::json(500, ['ok' => false, 'code' => 'INTERNAL_SERVER_ERROR', 'message' => 'خطای داخلی سرور.']);
            }
            return;
        }
        self::json(404, ['ok' => false, 'code' => 'NOT_FOUND', 'message' => 'مسیر مورد نظر یافت نشد.']);
    }

    /** @param array<string,mixed> $payload */
    public static function json(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        echo $encoded === false ? '{"ok":false,"code":"ENCODING_ERROR"}' : $encoded;
    }
}
