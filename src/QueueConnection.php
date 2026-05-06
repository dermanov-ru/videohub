<?php

declare(strict_types=1);

use PhpAmqpLib\Connection\AMQPStreamConnection;

final class QueueConnection
{
    public static function create(int $attempts = 20, int $delaySeconds = 2): AMQPStreamConnection
    {
        $host = getenv('RABBITMQ_HOST') ?: 'rabbitmq';
        $port = (int) (getenv('RABBITMQ_PORT') ?: 5672);
        $user = getenv('RABBITMQ_USER') ?: 'guest';
        $password = getenv('RABBITMQ_PASSWORD') ?: 'guest';
        $connectionTimeout = self::envFloat('RABBITMQ_CONNECTION_TIMEOUT', 3.0);
        $readWriteTimeout = self::envFloat('RABBITMQ_READ_WRITE_TIMEOUT', 3.0);

        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return new AMQPStreamConnection(
                    $host,
                    $port,
                    $user,
                    $password,
                    '/',
                    false,
                    'AMQPLAIN',
                    null,
                    'en_US',
                    $connectionTimeout,
                    $readWriteTimeout,
                );
            } catch (Throwable $exception) {
                $lastError = $exception;
                sleep($delaySeconds);
            }
        }

        throw new RuntimeException('Could not connect to RabbitMQ: ' . ($lastError?->getMessage() ?? 'unknown error'));
    }

    public static function queueName(): string
    {
        return getenv('RABBITMQ_QUEUE') ?: 'video_transcoding';
    }

    private static function envFloat(string $name, float $default): float
    {
        $value = getenv($name);
        if ($value === false || trim($value) === '') {
            return $default;
        }

        $floatValue = (float) $value;
        return $floatValue > 0 ? $floatValue : $default;
    }
}
