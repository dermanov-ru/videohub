<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();

$repository = app_repository();
$errors = [];
$notice = null;
$maxUploadBytes = 500 * 1024 * 1024;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $file = $_FILES['video'] ?? null;
    $title = trim((string) ($_POST['title'] ?? ''));

    if (!is_array($file)) {
        $errors[] = 'Выберите MP4-файл для загрузки.';
    } elseif (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errors[] = upload_error_message((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE));
    } elseif (!is_uploaded_file((string) $file['tmp_name'])) {
        $errors[] = 'Файл не прошёл проверку загрузки.';
    } elseif ((int) $file['size'] > $maxUploadBytes) {
        $errors[] = 'Файл превышает лимит 500 MB.';
    } else {
        $originalName = (string) $file['name'];
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $mimeType = function_exists('mime_content_type') ? (string) mime_content_type((string) $file['tmp_name']) : '';

        if ($extension !== 'mp4') {
            $errors[] = 'Поддерживаются только файлы с расширением .mp4.';
        }

        if ($mimeType !== '' && !in_array($mimeType, ['video/mp4', 'application/mp4', 'video/quicktime'], true)) {
            $errors[] = 'Файл не похож на MP4-видео. MIME type: ' . $mimeType;
        }
    }

    if ($errors === []) {
        $id = bin2hex(random_bytes(8));
        $safeTitle = $title !== '' ? $title : pathinfo((string) $file['name'], PATHINFO_FILENAME);
        $originalRelativePath = 'storage/originals/' . $id . '.mp4';
        $hlsRelativeDirectory = 'storage/hls/' . $id;
        $hlsRelativePlaylist = $hlsRelativeDirectory . '/index.m3u8';
        $originalAbsolutePath = public_path($originalRelativePath);
        $hlsAbsoluteDirectory = public_path($hlsRelativeDirectory);

        if (!move_uploaded_file((string) $file['tmp_name'], $originalAbsolutePath)) {
            $errors[] = 'Не удалось сохранить оригинальный файл.';
        } else {
            $video = [
                'id' => $id,
                'title' => $safeTitle,
                'original_filename' => (string) $file['name'],
                'original_path' => $originalRelativePath,
                'hls_playlist_path' => $hlsRelativePlaylist,
                'status' => 'processing',
                'ffmpeg_log' => '',
                'created_at' => gmdate(DATE_ATOM),
                'updated_at' => gmdate(DATE_ATOM),
            ];

            $repository->create($video);

            $processor = new VideoProcessor();
            $result = $processor->convertToHls($video + [
                'original_absolute_path' => $originalAbsolutePath,
                'hls_absolute_directory' => $hlsAbsoluteDirectory,
            ]);

            $repository->update($id, [
                'status' => $result['success'] ? 'ready' : 'failed',
                'ffmpeg_log' => $result['log'],
            ]);

            if ($result['success']) {
                redirect('watch.php?id=' . urlencode($id));
            }

            $notice = 'Видео загружено, но FFmpeg завершился с ошибкой. Лог сохранён в карточке видео.';
        }
    }
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Загрузка видео</title>
    <link rel="stylesheet" href="assets/styles.css">
</head>
<body>
<main class="container">
    <nav class="nav">
        <a href="index.php">Список видео</a>
    </nav>

    <section class="card">
        <h1>Загрузить MP4</h1>
        <p class="muted">После загрузки файл будет синхронно сконвертирован в HLS через FFmpeg.</p>

        <?php if ($notice !== null): ?>
            <div class="alert warning"><?= e($notice) ?></div>
        <?php endif; ?>

        <?php if ($errors !== []): ?>
            <div class="alert error">
                <?php foreach ($errors as $error): ?>
                    <p><?= e($error) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form method="post" enctype="multipart/form-data" class="form">
            <label>
                Название
                <input type="text" name="title" placeholder="Например: Demo video" value="<?= e($_POST['title'] ?? '') ?>">
            </label>

            <label>
                MP4-файл
                <input type="file" name="video" accept="video/mp4,.mp4" required>
            </label>

            <button type="submit">Загрузить и сконвертировать</button>
        </form>
    </section>
</main>
</body>
</html>
