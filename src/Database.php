<?php

declare(strict_types=1);

final class Database
{
    public static function connect(): PDO
    {
        $host = (string) getenv('MYSQL_HOST') ?: 'mysql';
        $port = (string) getenv('MYSQL_PORT') ?: '3306';
        $database = (string) getenv('MYSQL_DATABASE') ?: 'video_hls_demo';
        $user = (string) getenv('MYSQL_USER') ?: 'video_app';
        $password = (string) getenv('MYSQL_PASSWORD') ?: 'video_app_password';

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $host,
            $port,
            $database
        );

        return new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
