<?php
declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

use Denavand\Config;
use Denavand\Database;
use Denavand\Http\Router;

$config = Config::load();
$timezone = (string) $config->get('app.timezone', 'Asia/Tehran');
if (in_array($timezone, timezone_identifiers_list(), true)) {
    date_default_timezone_set($timezone);
}

$pdo = Database::connect($config);
$router = new Router();

$router->add('GET', '/api/health', static function () use ($pdo): void {
    // A successful response confirms PHP routing and a live MySQL connection.
    $pdo->query('SELECT 1')->fetchColumn();
    Router::json(200, [
        'ok' => true,
        'service' => 'denavand-api',
        'database' => 'connected',
        'time' => gmdate('c'),
    ]);
});

return ['config' => $config, 'pdo' => $pdo, 'router' => $router];
