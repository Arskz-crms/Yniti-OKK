<?php

namespace App\Database;

use App\Config\Env;
use PDO;

class Connection
{
    private static ?PDO $pdo = null;
    private static string $driver = '';

    public static function get(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }

        self::$driver = strtolower((string)Env::get('DB_CONNECTION', 'pgsql'));
        if (!in_array(self::$driver, ['pgsql', 'mysql'], true)) {
            throw new \RuntimeException('Unsupported DB_CONNECTION: ' . self::$driver);
        }

        $dsn = self::$driver === 'mysql'
            ? self::mysqlDsn()
            : self::pgsqlDsn();

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];

        if (self::$driver === 'mysql' && defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES utf8mb4";
        }

        self::$pdo = new PDO($dsn, Env::get('DB_USERNAME'), Env::get('DB_PASSWORD'), $options);

        return self::$pdo;
    }

    public static function driver(): string
    {
        if (self::$driver === '') {
            self::$driver = strtolower((string)Env::get('DB_CONNECTION', 'pgsql'));
        }

        return self::$driver;
    }

    private static function pgsqlDsn(): string
    {
        return 'pgsql:host=' . Env::get('DB_HOST', 'localhost') .
            ';port=' . Env::get('DB_PORT', '5432') .
            ';dbname=' . Env::get('DB_DATABASE');
    }

    private static function mysqlDsn(): string
    {
        return 'mysql:host=' . Env::get('DB_HOST', 'localhost') .
            ';port=' . Env::get('DB_PORT', '3306') .
            ';dbname=' . Env::get('DB_DATABASE') .
            ';charset=' . Env::get('DB_CHARSET', 'utf8mb4');
    }
}
