<?php

declare(strict_types=1);

use PhpAmqpLib\Message\AMQPMessage;

final class QueuePublisher
{
    public function __construct(
        private readonly QueueConnection $queue,
    ) {
    }

    public function publishVideo(string $videoId): void
    {
        try {
            $connection = $this->queue->connect(5, 1);
            $channel = $connection->channel();
            $queueName = $this->queue->queueName();

            $channel->queue_declare($queueName, false, true, false, false);

            $message = new AMQPMessage(
                json_encode(['video_id' => $videoId], JSON_THROW_ON_ERROR),
                [
                    'content_type' => 'application/json',
                    'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                ],
            );

            $channel->basic_publish($message, '', $queueName);
            $channel->close();
            $connection->close();
        } catch (Throwable $exception) {
            log_app('error', 'rabbitmq_publish_failed', [
                'video_id' => $videoId,
                'exception' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }
}
