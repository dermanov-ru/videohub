<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/helpers.php';

ensure_app_directories();

/**
 * @param array<string, mixed> $data
 */
function api_json_response(int $code, array $data): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (!str_starts_with($uri, '/api')) {
    api_json_response(404, ['error' => 'Not found']);
}

$path = substr($uri, strlen('/api'));
if ($path === '' || $path === false) {
    $path = '/';
}
if ($path === '' || $path[0] !== '/') {
    $path = '/' . ltrim((string) $path, '/');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$repository = app_repository();

if ($method === 'GET' && $path === '/config') {
    api_json_response(200, [
        'upload_service_public_url' => app_config()->uploadServicePublicUrl,
        'cdn_enabled' => app_config()->cdnEnabled,
        'cdn_public_url' => app_config()->cdnPublicUrl,
        'upload_max_bytes' => UploadLimits::MAX_BYTES,
        'upload_max_label' => UploadLimits::LABEL,
        'video_accept' => VideoContainerRules::htmlAcceptAttribute(),
        'auth_api_url' => app_config()->authApiUrl,
    ]);
}

if ($method === 'GET' && $path === '/categories') {
    api_json_response(200, ['categories' => VideoPresenter::categoriesPayload($repository->categoriesWithCounts())]);
}

if ($method === 'GET' && $path === '/videos') {
    $slug = trim((string) ($_GET['category_slug'] ?? ''));
    $videos = $slug !== ''
        ? $repository->allByCategorySlug($slug)
        : $repository->all();
    api_json_response(200, [
        'videos' => array_map(static fn (Video $v): array => VideoPresenter::feedPayload($v), $videos),
    ]);
}

if ($method === 'GET' && preg_match('#^/videos/([a-f0-9]{16})$#', $path, $m) === 1) {
    $video = $repository->find($m[1]);
    if ($video === null) {
        api_json_response(404, ['error' => 'Video not found']);
    }
    api_json_response(200, ['video' => VideoPresenter::detailPayload($video)]);
}

if ($method === 'GET' && $path === '/admin/overview') {
    $stuck = $repository->findByStatuses([VideoStatus::Queued, VideoStatus::Processing]);
    $all = $repository->all();
    $totals = admin_storage_totals();
    $sumOriginalsListed = 0;
    $sumHlsListed = 0;
    $sumThumbPreviewListed = 0;
    foreach ($all as $v) {
        $sumOriginalsListed += admin_video_original_file_bytes($v);
        $sumHlsListed += admin_video_hls_tree_bytes($v);
        $sumThumbPreviewListed += admin_video_thumb_preview_bytes($v);
    }

    /**
     * @return array<string, mixed>
     */
    $adminRow = static function (Video $v): array {
        $hb = admin_video_hls_tree_bytes($v);
        $tb = admin_video_thumb_preview_bytes($v);

        return array_merge(VideoPresenter::feedPayload($v), [
            'created_label' => $v->createdAt->format('d.m.y H:i'),
            'original_label' => admin_video_original_label($v),
            'hls_bytes' => $hb,
            'hls_label' => $hb > 0 ? format_storage_bytes_label($hb) : '—',
            'thumb_preview_bytes' => $tb,
            'thumb_preview_label' => $tb > 0 ? format_storage_bytes_label($tb) : '—',
        ]);
    };

    api_json_response(200, [
        'storage' => $totals,
        'storage_listed_sums' => [
            'originals' => $sumOriginalsListed,
            'hls' => $sumHlsListed,
            'thumb_preview' => $sumThumbPreviewListed,
        ],
        'stuck_videos' => array_map($adminRow, $stuck),
        'all_videos' => array_map($adminRow, $all),
        'stuck_count' => count($stuck),
        'total_count' => count($all),
    ]);
}

if ($method === 'POST' && $path === '/admin/actions') {
    $raw = file_get_contents('php://input');
    $body = json_decode((string) $raw, true);
    if (!is_array($body)) {
        api_json_response(400, ['ok' => false, 'error' => 'Invalid JSON']);
    }

    $action = trim((string) ($body['action'] ?? ''));
    $adminAction = AdminAction::tryFrom($action);

    if ($adminAction === AdminAction::DropStuck) {
        $stuck = $repository->findByStatuses([VideoStatus::Queued, VideoStatus::Processing]);
        $dropped = 0;
        foreach ($stuck as $video) {
            delete_video_storage_artifacts($video);
            if ($repository->delete($video->id)) {
                $dropped++;
            }
        }
        api_json_response(200, ['ok' => true, 'dropped' => $dropped]);
    }

    if ($adminAction === AdminAction::DeleteOne) {
        $videoId = trim((string) ($body['video_id'] ?? ''));
        if ($videoId === '' || preg_match('/^[a-f0-9]{16}$/i', $videoId) !== 1) {
            api_json_response(422, ['ok' => false, 'error' => 'Invalid video_id']);
        }
        $video = $repository->find($videoId);
        if ($video !== null) {
            delete_video_storage_artifacts($video);
            $repository->delete($videoId);
        }
        api_json_response(200, ['ok' => true]);
    }

    api_json_response(400, ['ok' => false, 'error' => 'Unknown action']);
}

if ($method === 'POST' && $path === '/upload') {
    $categories = $repository->categoriesWithCounts();
    $errors = [];
    $maxUploadBytes = UploadLimits::MAX_BYTES;
    $maxUploadSizeLabel = UploadLimits::LABEL;

    $file = $_FILES['video'] ?? null;
    $title = trim((string) ($_POST['title'] ?? ''));
    $categoryId = (int) ($_POST['category_id'] ?? 0);
    $categoryIds = array_map(static fn (Category $category): int => $category->id, $categories);
    $resolvedExt = null;

    if (!is_array($file)) {
        $errors[] = 'Выберите видеофайл для загрузки.';
    } elseif (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errors[] = UploadError::fromCode((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE))->message();
    } elseif (!is_uploaded_file((string) $file['tmp_name'])) {
        $errors[] = 'Файл не прошёл проверку загрузки.';
    } elseif ((int) $file['size'] > $maxUploadBytes) {
        $errors[] = 'Файл превышает лимит ' . $maxUploadSizeLabel . '.';
    } else {
        $originalName = (string) $file['name'];
        $resolvedExt = VideoContainerRules::normalizeExtensionFromFilename($originalName);
        if ($resolvedExt === null) {
            $errors[] = 'Поддерживаются только популярные видеоформаты (MP4, MOV, WebM, MKV и др.).';
        } else {
            $mimeErr = VideoContainerRules::validateFileOnDisk((string) $file['tmp_name'], $resolvedExt);
            if ($mimeErr !== null) {
                $errors[] = $mimeErr;
            }
        }
    }

    if ($categoryId <= 0 || !in_array($categoryId, $categoryIds, true)) {
        $errors[] = 'Выберите категорию видео.';
    }

    if ($errors !== []) {
        api_json_response(422, ['ok' => false, 'errors' => $errors]);
    }

    if ($resolvedExt === null || !is_array($file)) {
        api_json_response(422, ['ok' => false, 'errors' => ['Ошибка валидации файла.']]);
    }

    $id = bin2hex(random_bytes(8));
    $safeTitle = $title !== '' ? $title : pathinfo((string) $file['name'], PATHINFO_FILENAME);
    $originalRelativePath = 'storage/originals/' . $id . '.' . $resolvedExt;
    $hlsRelativePlaylist = 'storage/hls/' . $id . '/index.m3u8';
    $originalAbsolutePath = public_path($originalRelativePath);

    if (!move_uploaded_file((string) $file['tmp_name'], $originalAbsolutePath)) {
        api_json_response(500, ['ok' => false, 'errors' => ['Не удалось сохранить оригинальный файл.']]);
    }

    $selectedCategory = null;
    foreach ($categories as $cat) {
        if ($cat->id === $categoryId) {
            $selectedCategory = $cat;
            break;
        }
    }

    if ($selectedCategory === null) {
        api_json_response(422, ['ok' => false, 'errors' => ['Выберите категорию видео.']]);
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $storedSize = filesize($originalAbsolutePath);
    $originalSizeBytes = ($storedSize !== false && $storedSize > 0)
        ? (int) $storedSize
        : (int) ($file['size'] ?? 0);
    if ($originalSizeBytes <= 0) {
        $originalSizeBytes = null;
    }

    $video = new Video(
        id: $id,
        categoryId: $categoryId,
        categoryName: $selectedCategory->name,
        categorySlug: $selectedCategory->slug,
        title: $safeTitle,
        originalFilename: (string) $file['name'],
        originalPath: $originalRelativePath,
        originalSizeBytes: $originalSizeBytes,
        hlsPlaylistPath: $hlsRelativePlaylist,
        thumbnailPath: null,
        previewPath: null,
        status: VideoStatus::Queued,
        progressPercent: 0,
        hlsSegmentCount: null,
        durationSeconds: null,
        ffmpegLog: '',
        queuedAt: $now,
        processingStartedAt: null,
        processedAt: null,
        createdAt: $now,
        updatedAt: $now,
        viewsCount: 0,
    );

    $repository->create($video);

    try {
        app_publisher()->publishVideo($id);
        api_json_response(200, [
            'ok' => true,
            'video_id' => $id,
            'watch_url' => $video->watchUrl(),
        ]);
    } catch (Throwable $exception) {
        $errorMessage = 'Could not enqueue video job: ' . $exception->getMessage();
        $repository->update($id, [
            'status' => VideoStatus::Failed,
            'ffmpeg_log' => $errorMessage,
            'processed_at' => gmdate(DATE_ATOM),
        ]);
        api_json_response(500, [
            'ok' => false,
            'errors' => [$errorMessage],
            'video_id' => $id,
            'watch_url' => $video->watchUrl(),
        ]);
    }
}

api_json_response(404, ['error' => 'Not found']);
