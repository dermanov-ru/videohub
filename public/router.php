<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$publicPath = __DIR__ . $path;

// Отдаём существующие файлы из public/ как статику (в т.ч. .php: health, status, view, upload_register)
if ($path !== '/' && is_file($publicPath)) {
    return false;
}

// JSON API
if (str_starts_with($path, '/api')) {
    require __DIR__ . '/api/index.php';

    return true;
}

// SPA (Vue): все GET-маршруты клиента без соответствующего файла
$spaIndex = __DIR__ . '/index.html';
if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && is_file($spaIndex)
    && !str_starts_with($path, '/storage')
) {
    if ($path === '/' || !is_file($publicPath)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($spaIndex);

        return true;
    }
}

return false;
