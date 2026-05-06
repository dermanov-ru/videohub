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

init_request_context();
