<?php

declare(strict_types=1);

/**
 * Корреляция запроса и структурные логи (одна JSON-строка в error_log на событие).
 */
function init_request_context(): void
{
    if (defined('VH_REQUEST_CONTEXT_INIT')) {
        return;
    }

    define('VH_REQUEST_CONTEXT_INIT', true);

    $headerId = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
    $headerId = is_string($headerId) ? trim($headerId) : '';
    if ($headerId !== '' && strlen($headerId) <= 128) {
        define('VH_REQUEST_ID', $headerId);

        return;
    }

    try {
        $bytes = random_bytes(16);
    } catch (Throwable) {
        define('VH_REQUEST_ID', 'req_' . bin2hex((string) microtime(true)));

        return;
    }

    define('VH_REQUEST_ID', 'req_' . bin2hex($bytes));
}

function request_id(): string
{
    init_request_context();

    return defined('VH_REQUEST_ID') ? (string) constant('VH_REQUEST_ID') : 'req_unknown';
}

/**
 * @param array<string, mixed> $context
 */
function log_app(string $level, string $message, array $context = []): void
{
    $payload = array_merge(
        [
            'ts' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => $level,
            'message' => $message,
            'request_id' => request_id(),
        ],
        $context,
    );

    error_log(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
