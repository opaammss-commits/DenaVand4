<?php
declare(strict_types=1);

namespace Denavand;

use RuntimeException;

final class Config
{
    /** @param array<string,mixed> $values */
    private function __construct(private array $values) {}

    public static function load(?string $file = null): self
    {
        $file ??= getenv('DENAVAND_CONFIG_FILE') ?: dirname(__DIR__, 2) . '/config.php';
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Server configuration is missing or unreadable.');
        }
        $values = require $file;
        if (!is_array($values)) {
            throw new RuntimeException('Server configuration must return an array.');
        }
        return new self($values);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    public function requireString(string $key): string
    {
        $value = $this->get($key);
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException('Required server configuration is missing: ' . $key);
        }
        return trim($value);
    }
}
