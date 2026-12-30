<?php
declare(strict_types=1);

namespace Denavand;

use PDO;
use RuntimeException;
use Throwable;

final class Database
{
    public static function connect(Config $config): PDO
    {
        $host = $config->requireString('database.host');
        $name = $config->requireString('database.name');
        $user = $config->requireString('database.user');
        $password = (string) $config->get('database.password', '');
        $charset = (string) $config->get('database.charset', 'utf8mb4');
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $charset)) {
            throw new RuntimeException('Invalid database charset configuration.');
        }
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $host, $name, $charset);
        try {
            return new PDO($dsn, $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                PDO::ATTR_TIMEOUT => 8,
            ]);
        } catch (Throwable $e) {
            // Never expose DSN, username, password, or driver details to HTTP clients.
            throw new RuntimeException('Database connection failed.', 0, $e);
        }
    }
}
