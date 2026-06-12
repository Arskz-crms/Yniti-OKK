<?php

namespace App\Config;

class Env
{
    private static array $data = [];

    public static function load(string $path): void
    {
        if (!file_exists($path)) {
            throw new \RuntimeException(".env file not found: {$path}");
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
            self::$data[trim($key)] = trim($value);
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::$data[$key] ?? getenv($key) ?: $default;
    }

    public static function int(string $key, int $default = 0): int
    {
        return (int) self::get($key, (string)$default);
    }

    public static function list(string $key, array $default = []): array
    {
        $value = self::get($key);

        if (!$value) {
            return $default;
        }

        return array_values(array_filter(array_map('trim', explode(',', strtolower($value)))));
    }
}
