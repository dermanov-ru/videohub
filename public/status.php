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

$progressPercent = match (true) {
    $video->status === VideoStatus::Ready => 100,
    $video->status === VideoStatus::Failed => $video->clampedProgress(),
    default => $video->clampedProgress(),
};

echo json_encode([
    'id' => $video->id,
    'status' => $video->status->value,
    'label' => $video->status->label(),
    'progress_percent' => $progressPercent,
    'duration_seconds' => $video->durationSeconds,
    'original_size_bytes' => $video->originalSizeBytes,
    'watch_url' => $video->watchUrl(),
    'updated_at' => $video->updatedAt->format(DATE_ATOM),
    'queued_at' => $video->queuedAt?->format(DATE_ATOM),
    'processing_started_at' => $video->processingStartedAt?->format(DATE_ATOM),
    'processed_at' => $video->processedAt?->format(DATE_ATOM),
    'ffmpeg_log' => $video->status === VideoStatus::Failed ? $video->ffmpegLog : '',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
