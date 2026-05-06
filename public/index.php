<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();

$videos = app_repository()->all();
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PHP Video HLS Demo</title>
    <link rel="stylesheet" href="assets/styles.css">
</head>
<body>
<main class="container">
    <header class="hero">
        <div>
            <p class="eyebrow">PHP 8 + FFmpeg + HLS.js</p>
            <h1>Video HLS Demo</h1>
            <p class="muted">Минимальный учебный streaming pipeline: загрузка MP4, генерация HLS и playback в браузере.</p>
        </div>
        <a class="button" href="upload.php">Загрузить видео</a>
    </header>

    <section class="card">
        <h2>Видео</h2>

        <?php if ($videos === []): ?>
            <p class="empty">Пока нет загруженных видео.</p>
        <?php else: ?>
            <div class="video-list">
                <?php foreach ($videos as $video): ?>
                    <article class="video-card">
                        <div>
                            <h3><?= e((string) ($video['title'] ?? 'Untitled')) ?></h3>
                            <p class="muted">
                                <?= e((string) ($video['original_filename'] ?? 'unknown.mp4')) ?>
                                · <?= e((string) ($video['created_at'] ?? '')) ?>
                            </p>
                        </div>

                        <span class="status status-<?= e((string) ($video['status'] ?? 'unknown')) ?>">
                            <?= e(status_label((string) ($video['status'] ?? 'unknown'))) ?>
                        </span>

                        <div class="actions">
                            <?php if (($video['status'] ?? '') === 'ready'): ?>
                                <a href="watch.php?id=<?= urlencode((string) $video['id']) ?>">Смотреть</a>
                            <?php else: ?>
                                <a href="watch.php?id=<?= urlencode((string) $video['id']) ?>">Статус</a>
                            <?php endif; ?>

                            <?php if (($video['ffmpeg_log'] ?? '') !== ''): ?>
                                <details>
                                    <summary>FFmpeg log</summary>
                                    <pre><?= e((string) $video['ffmpeg_log']) ?></pre>
                                </details>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
