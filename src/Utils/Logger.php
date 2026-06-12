<?php

namespace App\Utils;

use App\Database\Connection;

class Logger
{
    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    private static function write(string $level, string $message, array $context = []): void
    {
        $line = '[' . date('Y-m-d H:i:s') . "] {$level}: {$message} " .
            json_encode($context, JSON_UNESCAPED_UNICODE) . PHP_EOL;

        file_put_contents(__DIR__ . '/../../logs/app.log', $line, FILE_APPEND);

        try {
            $stmt = Connection::get()->prepare(
                'INSERT INTO app_logs(level, message, context) VALUES(:level, :message, :context)'
            );
            $stmt->execute([
                'level' => $level,
                'message' => $message,
                'context' => json_encode($context, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
        }
    }
}
