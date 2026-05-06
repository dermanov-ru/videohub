<?php

declare(strict_types=1);

use PhpAmqpLib\Connection\AMQPStreamConnection;

final class QueueConnection
{
    public function __construct(
        private readonly AppConfig $config,
    ) {
    }

    public function connect(int $attempts = 20, int $delaySeconds = 2): AMQPStreamConnection
    {
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return new AMQPStreamConnection(
                    $this->config->rabbitHost,
                    $this->config->rabbitPort,
                    $this->config->rabbitUser,
                    $this->config->rabbitPassword,
                    '/',
                    false,
                    'AMQPLAIN',
                    null,
                    'en_US',
                    $this->config->rabbitConnectionTimeout,
                    $this->config->rabbitReadWriteTimeout,
                );
            } catch (Throwable $exception) {
                $lastError = $exception;
                sleep($delaySeconds);
            }
        }

        throw new RuntimeException('Could not connect to RabbitMQ: ' . ($lastError?->getMessage() ?? 'unknown error'));
    }

    public function queueName(): string
    {
        return $this->config->rabbitQueue;
    }
}
