<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$publicPath = __DIR__ . $path;

if ($path !== '/' && is_file($publicPath)) {
    return false;
}

if (preg_match('#^/category/([a-z0-9-]+)/?$#', $path, $matches) === 1) {
    $_GET['slug'] = $matches[1];
    require __DIR__ . '/category.php';
    return true;
}

return false;
