<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$videoId = trim((string) ($_POST['video_id'] ?? ''));
$viewerKey = trim((string) ($_POST['viewer_key'] ?? ''));

if ($videoId === '' || $viewerKey === '') {
    http_response_code(422);
    echo json_encode(['error' => 'video_id and viewer_key are required'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!preg_match('/^[a-zA-Z0-9_-]{16,128}$/', $viewerKey)) {
    http_response_code(422);
    echo json_encode(['error' => 'viewer_key has invalid format'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$repository = app_repository();
$video = $repository->find($videoId);

if ($video === null) {
    http_response_code(404);
    echo json_encode(['error' => 'Video not found'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$created = $repository->recordView($videoId, $viewerKey);

echo json_encode([
    'created' => $created,
    'views_count' => $repository->countViews($videoId),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
