<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

ensure_app_directories();

$acceptJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
$contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
$isJsonBody = str_contains($contentType, 'application/json');

/**
 * @param array<string, mixed> $payload
 */
function upload_register_json(int $statusCode, array $payload): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (!$acceptJson && !$isJsonBody)) {
    http_response_code(415);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'errors' => ['Ожидается POST с JSON (Accept или Content-Type: application/json).']], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode((string) $raw, true);
if (!is_array($data)) {
    upload_register_json(400, ['ok' => false, 'errors' => ['Некорректный JSON.']]);
}

$uploadId = trim((string) ($data['upload_id'] ?? ''));
$title = trim((string) ($data['title'] ?? ''));
$categoryId = (int) ($data['category_id'] ?? 0);
$originalFilename = trim((string) ($data['original_filename'] ?? ''));
$extension = strtolower(trim((string) ($data['original_extension'] ?? '')));
if ($extension === '' && $originalFilename !== '') {
    $extension = (string) (VideoContainerRules::normalizeExtensionFromFilename($originalFilename) ?? '');
}

$repository = app_repository();
$categories = $repository->categoriesWithCounts();

$result = VideoUploadRegistration::enqueueFromStoredOriginal(
    $repository,
    $uploadId,
    $extension,
    $categoryId,
    $title,
    $originalFilename,
    $categories,
);

if ($result->ok) {
    $watchUrl = $result->watchUrl ?? '';
    upload_register_json(200, [
        'ok' => true,
        'video_id' => $result->videoId,
        'watch_url' => $watchUrl,
        'duplicate' => $result->duplicate,
    ]);
}

$status = 422;
foreach ($result->errors as $err) {
    if (str_starts_with($err, 'Could not enqueue')) {
        $status = 500;
        break;
    }
}

upload_register_json($status, [
    'ok' => false,
    'errors' => $result->errors,
    'video_id' => $result->videoId,
    'watch_url' => $result->watchUrl,
]);
