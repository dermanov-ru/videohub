<?php

declare(strict_types=1);

$autoloadPath = __DIR__ . '/../vendor/autoload.php';
if (is_file($autoloadPath)) {
    require_once $autoloadPath;
}

require_once __DIR__ . '/VideoRepository.php';
require_once __DIR__ . '/VideoProcessor.php';
require_once __DIR__ . '/QueueConnection.php';
require_once __DIR__ . '/QueuePublisher.php';
require_once __DIR__ . '/Database.php';

function base_path(string $path = ''): string
{
    $base = dirname(__DIR__);

    return $path === '' ? $base : $base . DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR);
}

function public_path(string $path = ''): string
{
    $base = base_path('public');

    return $path === '' ? $base : $base . DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR);
}

function data_path(string $path = ''): string
{
    $base = base_path('data');

    return $path === '' ? $base : $base . DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR);
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function app_repository(): VideoRepository
{
    return new VideoRepository(Database::connect());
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

function upload_error_message(int $code): string
{
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Файл слишком большой для текущих настроек PHP.',
        UPLOAD_ERR_PARTIAL => 'Файл был загружен не полностью.',
        UPLOAD_ERR_NO_FILE => 'Выберите MP4-файл для загрузки.',
        UPLOAD_ERR_NO_TMP_DIR => 'На сервере не настроена временная директория для загрузок.',
        UPLOAD_ERR_CANT_WRITE => 'Не удалось записать загруженный файл на диск.',
        UPLOAD_ERR_EXTENSION => 'PHP-расширение остановило загрузку файла.',
        default => 'Неизвестная ошибка загрузки.',
    };
}

function status_label(string $status): string
{
    return match ($status) {
        'queued' => 'в очереди',
        'ready' => 'готово',
        'processing' => 'обработка',
        'failed' => 'ошибка',
        default => $status,
    };
}
