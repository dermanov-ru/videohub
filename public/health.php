<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/paths.php';
require_once __DIR__ . '/../src/RequestContext.php';
require_once __DIR__ . '/../src/Config/AppConfig.php';
require_once __DIR__ . '/../src/Database.php';

init_request_context();

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = Database::connect(AppConfig::fromEnv());
    $pdo->query('SELECT 1');
    http_response_code(200);
    echo json_encode([
        'status' => 'ok',
        'mysql' => true,
        'request_id' => request_id(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $exception) {
    log_app('error', 'health_check_failed', [
        'exception' => $exception->getMessage(),
    ]);
    http_response_code(503);
    echo json_encode([
        'status' => 'degraded',
        'mysql' => false,
        'request_id' => request_id(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
