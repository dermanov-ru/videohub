<?php

declare(strict_types=1);

final class Database
{
    private static ?PDO $pdo = null;

    /** Используем одно PDO на процесс (php -S): без этого каждый запрос открывает новый TCP к MySQL. */
    public static function connect(?AppConfig $config = null): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $config ??= AppConfig::fromEnv();

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $config->mysqlHost,
            $config->mysqlPort,
            $config->mysqlDatabase
        );

        self::$pdo = new PDO($dsn, $config->mysqlUser, $config->mysqlPassword, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        return self::$pdo;
    }
}
