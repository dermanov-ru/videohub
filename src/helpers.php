<?php

declare(strict_types=1);

$autoloadPath = __DIR__ . '/../vendor/autoload.php';
if (is_file($autoloadPath)) {
    require_once $autoloadPath;
}

require_once __DIR__ . '/paths.php';
require_once __DIR__ . '/RequestContext.php';
require_once __DIR__ . '/Domain/VideoStatus.php';
require_once __DIR__ . '/Domain/UploadError.php';
require_once __DIR__ . '/Domain/AdminAction.php';
require_once __DIR__ . '/Domain/ConversionResult.php';
require_once __DIR__ . '/Domain/Category.php';
require_once __DIR__ . '/Domain/Video.php';
require_once __DIR__ . '/VideoPresenter.php';
require_once __DIR__ . '/Config/AppConfig.php';
require_once __DIR__ . '/Config/UploadLimits.php';
require_once __DIR__ . '/VideoContainerRules.php';
require_once __DIR__ . '/VideoUploadRegistration.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/VideoRepository.php';
require_once __DIR__ . '/VideoProcessor.php';
require_once __DIR__ . '/QueueConnection.php';
require_once __DIR__ . '/QueuePublisher.php';

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function app_config(): AppConfig
{
    /** @var AppConfig|null */
    static $config = null;

    return $config ??= AppConfig::fromEnv();
}

function app_repository(): VideoRepository
{
    return new VideoRepository(Database::connect(app_config()));
}

function app_publisher(): QueuePublisher
{
    /** @var QueuePublisher|null */
    static $publisher = null;

    return $publisher ??= new QueuePublisher(new QueueConnection(app_config()));
}

function ensure_app_directories(): void
{
    $directories = [
        data_path(),
        public_path('storage/originals'),
        public_path('storage/hls'),
        public_path('storage/thumbnails'),
        public_path('storage/previews'),
    ];

    foreach ($directories as $directory) {
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
    }

    $legacyMetadataFile = data_path('videos.json');
    if (!is_file($legacyMetadataFile)) {
        file_put_contents($legacyMetadataFile, "[]\n");
    }
}

/**
 * Remove a directory tree. Caller must ensure $path is intended for deletion.
 */
function remove_directory_recursive(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = scandir($path);
    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $full = $path . DIRECTORY_SEPARATOR . $item;
        if (is_dir($full)) {
            remove_directory_recursive($full);
        } elseif (is_file($full)) {
            unlink($full);
        }
    }

    rmdir($path);
}

/**
 * Resolve a path relative to public/ to an absolute path only if it lies under public/storage/.
 *
 * @return non-empty-string|null
 */
function resolve_safe_public_storage_path(string $relativePath): ?string
{
    $relative = ltrim(str_replace('\\', '/', $relativePath), '/');
    if ($relative === '' || str_contains($relative, '..')) {
        return null;
    }

    $absolute = public_path($relative);
    $storageRoot = realpath(public_path('storage'));
    if ($storageRoot === false) {
        return null;
    }

    if (!file_exists($absolute)) {
        return null;
    }

    $resolved = realpath($absolute);
    if ($resolved === false) {
        return null;
    }

    $prefix = $storageRoot . DIRECTORY_SEPARATOR;
    if ($resolved !== $storageRoot && !str_starts_with($resolved, $prefix)) {
        return null;
    }

    return $resolved;
}

function delete_video_storage_artifacts(Video $video): void
{
    $resolvedOriginal = resolve_safe_public_storage_path($video->originalPath);
    if ($resolvedOriginal !== null && is_file($resolvedOriginal)) {
        unlink($resolvedOriginal);
    }

    if ($video->hlsPlaylistPath !== '') {
        $hlsDirRelative = dirname(str_replace('\\', '/', $video->hlsPlaylistPath));
        if ($hlsDirRelative !== '.' && $hlsDirRelative !== '') {
            $resolvedDir = resolve_safe_public_storage_path($hlsDirRelative);
            if ($resolvedDir !== null && is_dir($resolvedDir)) {
                remove_directory_recursive($resolvedDir);
            }
        }
    }

    if ($video->thumbnailPath !== null && $video->thumbnailPath !== '') {
        $resolvedThumb = resolve_safe_public_storage_path($video->thumbnailPath);
        if ($resolvedThumb !== null && is_file($resolvedThumb)) {
            unlink($resolvedThumb);
        }
    }

    if ($video->previewPath !== null && $video->previewPath !== '') {
        $resolvedPreview = resolve_safe_public_storage_path($video->previewPath);
        if ($resolvedPreview !== null && is_file($resolvedPreview)) {
            unlink($resolvedPreview);
        }
    }
}

function format_storage_bytes_label(int $bytes): string
{
    $units = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'];
    $size = (float) $bytes;
    $u = 0;
    while ($size >= 1024.0 && $u < count($units) - 1) {
        $size /= 1024.0;
        $u++;
    }

    if ($u === 0) {
        return sprintf('%d %s', $bytes, $units[0]);
    }

    return sprintf($size >= 10 ? '%.0f %s' : '%.1f %s', $size, $units[$u]);
}

function admin_directory_size_bytes(string $absoluteDir): int
{
    if (!is_dir($absoluteDir)) {
        return 0;
    }

    $total = 0;
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($absoluteDir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isFile()) {
                $total += $fileInfo->getSize();
            }
        }
    } catch (Throwable) {
        return $total;
    }

    return $total;
}

function admin_bytes_in_public_storage_path(string $relativePath): int
{
    $resolved = resolve_safe_public_storage_path($relativePath);
    if ($resolved === null) {
        return 0;
    }
    if (is_file($resolved)) {
        return (int) filesize($resolved);
    }
    if (is_dir($resolved)) {
        return admin_directory_size_bytes($resolved);
    }

    return 0;
}

/**
 * @return array{completed: int, partial: int}
 */
function admin_originals_disk_breakdown(): array
{
    $completed = 0;
    $partial = 0;
    $dir = public_path('storage/originals');
    if (!is_dir($dir)) {
        return ['completed' => $completed, 'partial' => $partial];
    }

    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path)) {
            continue;
        }
        $sz = (int) filesize($path);
        if (str_ends_with(strtolower($name), '.part')) {
            $partial += $sz;
        } else {
            $completed += $sz;
        }
    }

    return ['completed' => $completed, 'partial' => $partial];
}

/**
 * @return array{
 *     total: int,
 *     originals_completed: int,
 *     originals_partial: int,
 *     hls: int,
 *     thumbnails: int,
 *     previews: int,
 *     derived: int
 * }
 */
function admin_storage_totals(): array
{
    $orig = admin_originals_disk_breakdown();
    $hls = admin_bytes_in_public_storage_path('storage/hls');
    $thumbnails = admin_bytes_in_public_storage_path('storage/thumbnails');
    $previews = admin_bytes_in_public_storage_path('storage/previews');
    $derived = $hls + $thumbnails + $previews;
    $total = $orig['completed'] + $orig['partial'] + $derived;

    return [
        'total' => $total,
        'originals_completed' => $orig['completed'],
        'originals_partial' => $orig['partial'],
        'hls' => $hls,
        'thumbnails' => $thumbnails,
        'previews' => $previews,
        'derived' => $derived,
    ];
}

function admin_video_original_file_bytes(Video $video): int
{
    return admin_bytes_in_public_storage_path($video->originalPath);
}

function admin_video_hls_tree_bytes(Video $video): int
{
    if ($video->hlsPlaylistPath === '') {
        return 0;
    }
    $dir = dirname(str_replace('\\', '/', $video->hlsPlaylistPath));

    return admin_bytes_in_public_storage_path($dir);
}

function admin_video_thumb_preview_bytes(Video $video): int
{
    $thumb = $video->thumbnailPath !== null && $video->thumbnailPath !== ''
        ? admin_bytes_in_public_storage_path($video->thumbnailPath)
        : 0;
    $preview = $video->previewPath !== null && $video->previewPath !== ''
        ? admin_bytes_in_public_storage_path($video->previewPath)
        : 0;

    return $thumb + $preview;
}

function admin_video_original_label(Video $video): string
{
    $disk = admin_video_original_file_bytes($video);
    if ($disk > 0) {
        return format_storage_bytes_label($disk);
    }

    $db = $video->originalSizeBytes;
    if ($db !== null && $db > 0) {
        return format_storage_bytes_label($db) . ' (файл отсутствует)';
    }

    return '—';
}

init_request_context();
