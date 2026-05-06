<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();

header('Content-Type: application/json; charset=utf-8');

$id = (string) ($_GET['id'] ?? '');
$video = $id !== '' ? app_repository()->find($id) : null;

if ($video === null) {
    http_response_code(404);
    echo json_encode([
        'error' => 'Video not found',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$status = (string) ($video['status'] ?? 'unknown');
$progressPercent = match ($status) {
    'ready' => 100,
    'failed' => (int) ($video['progress_percent'] ?? 0),
    default => max(0, min(100, (int) ($video['progress_percent'] ?? 0))),
};

echo json_encode([
    'id' => $video['id'] ?? null,
    'status' => $status,
    'label' => status_label($status),
    'progress_percent' => $progressPercent,
    'watch_url' => 'watch.php?id=' . urlencode((string) ($video['id'] ?? '')),
    'updated_at' => $video['updated_at'] ?? null,
    'queued_at' => $video['queued_at'] ?? null,
    'processing_started_at' => $video['processing_started_at'] ?? null,
    'processed_at' => $video['processed_at'] ?? null,
    'ffmpeg_log' => $status === 'failed' ? ($video['ffmpeg_log'] ?? '') : '',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
