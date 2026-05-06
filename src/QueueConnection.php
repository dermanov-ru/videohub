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

        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return new AMQPStreamConnection($host, $port, $user, $password);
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
}
