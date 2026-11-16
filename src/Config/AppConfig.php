<?php

declare(strict_types=1);

final readonly class AppConfig
{
    public function __construct(
        public string $mysqlHost,
        public string $mysqlPort,
        public string $mysqlDatabase,
        public string $mysqlUser,
        public string $mysqlPassword,
        public string $rabbitHost,
        public int $rabbitPort,
        public string $rabbitUser,
        public string $rabbitPassword,
        public string $rabbitQueue,
        public float $rabbitConnectionTimeout,
        public float $rabbitReadWriteTimeout,
        public ?string $uploadServicePublicUrl,
        public bool $cdnEnabled,
        public ?string $cdnPublicUrl,
        public ?string $authApiUrl,
    ) {
    }

    public static function fromEnv(): self
    {
        $uploadRaw = getenv('UPLOAD_SERVICE_PUBLIC_URL');
        $uploadUrl = ($uploadRaw === false || trim((string) $uploadRaw) === '')
            ? null
            : rtrim(trim((string) $uploadRaw), '/');

        $cdnEnabled = self::envBool('CDN_ENABLED', false);
        $cdnRaw = getenv('CDN_PUBLIC_URL');
        $cdnUrl = ($cdnRaw === false || trim((string) $cdnRaw) === '')
            ? null
            : rtrim(trim((string) $cdnRaw), '/');

        // Вход через Telegram-бота живёт в api.dermanov.ru; запись на edge закрыта forward_auth.
        $authRaw = getenv('AUTH_API_PUBLIC_URL');
        $authUrl = ($authRaw === false || trim((string) $authRaw) === '')
            ? null
            : rtrim(trim((string) $authRaw), '/');

        return new self(
            mysqlHost: (string) (getenv('MYSQL_HOST') ?: 'mysql'),
            mysqlPort: (string) (getenv('MYSQL_PORT') ?: '3306'),
            mysqlDatabase: (string) (getenv('MYSQL_DATABASE') ?: 'video_hls_demo'),
            mysqlUser: (string) (getenv('MYSQL_USER') ?: 'video_app'),
            mysqlPassword: (string) (getenv('MYSQL_PASSWORD') ?: 'video_app_password'),
            rabbitHost: (string) (getenv('RABBITMQ_HOST') ?: 'rabbitmq'),
            rabbitPort: (int) (getenv('RABBITMQ_PORT') ?: 5672),
            rabbitUser: (string) (getenv('RABBITMQ_USER') ?: 'guest'),
            rabbitPassword: (string) (getenv('RABBITMQ_PASSWORD') ?: 'guest'),
            rabbitQueue: (string) (getenv('RABBITMQ_QUEUE') ?: 'video_transcoding'),
            rabbitConnectionTimeout: self::envFloat('RABBITMQ_CONNECTION_TIMEOUT', 3.0),
            rabbitReadWriteTimeout: self::envFloat('RABBITMQ_READ_WRITE_TIMEOUT', 3.0),
            uploadServicePublicUrl: $uploadUrl,
            cdnEnabled: $cdnEnabled,
            cdnPublicUrl: $cdnUrl,
            authApiUrl: $authUrl,
        );
    }

    private static function envFloat(string $name, float $default): float
    {
        $value = getenv($name);
        if ($value === false || trim((string) $value) === '') {
            return $default;
        }

        $floatValue = (float) $value;

        return $floatValue > 0 ? $floatValue : $default;
    }

    private static function envBool(string $name, bool $default): bool
    {
        $value = getenv($name);
        if ($value === false) {
            return $default;
        }

        $v = strtolower(trim((string) $value));
        if ($v === '') {
            return $default;
        }

        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }
}
