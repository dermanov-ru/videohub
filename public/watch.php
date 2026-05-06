<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();

$id = (string) ($_GET['id'] ?? '');
$video = $id !== '' ? app_repository()->find($id) : null;
$playlistUrl = $video !== null ? (string) ($video['hls_playlist_path'] ?? '') : '';
$isReady = $video !== null && ($video['status'] ?? '') === 'ready' && $playlistUrl !== '';
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($video['title'] ?? 'Видео не найдено') ?></title>
    <link rel="stylesheet" href="assets/styles.css">
    <script src="https://cdn.jsdelivr.net/npm/hls.js@latest"></script>
</head>
<body>
<main class="container">
    <nav class="nav">
        <a href="index.php">Список видео</a>
        <a href="upload.php">Загрузить ещё</a>
    </nav>

    <section class="card">
        <?php if ($video === null): ?>
            <h1>Видео не найдено</h1>
            <p class="muted">Проверьте ссылку или вернитесь к списку видео.</p>
        <?php elseif (!$isReady): ?>
            <h1><?= e((string) ($video['title'] ?? 'Видео')) ?></h1>
            <div class="alert warning">Видео сейчас имеет статус: <?= e(status_label((string) ($video['status'] ?? 'unknown'))) ?>.</div>

            <?php if (($video['ffmpeg_log'] ?? '') !== ''): ?>
                <details open>
                    <summary>FFmpeg log</summary>
                    <pre><?= e((string) $video['ffmpeg_log']) ?></pre>
                </details>
            <?php endif; ?>
        <?php else: ?>
            <h1><?= e((string) ($video['title'] ?? 'Видео')) ?></h1>
            <video id="player" controls playsinline></video>
            <p id="player-message" class="muted"></p>
        <?php endif; ?>
    </section>
</main>

<?php if ($isReady): ?>
    <script>
        const video = document.getElementById('player');
        const message = document.getElementById('player-message');
        const source = <?= json_encode($playlistUrl, JSON_UNESCAPED_SLASHES) ?>;

        if (video.canPlayType('application/vnd.apple.mpegurl')) {
            video.src = source;
            message.textContent = 'Используется native HLS playback.';
        } else if (window.Hls && Hls.isSupported()) {
            const hls = new Hls();
            hls.loadSource(source);
            hls.attachMedia(video);
            message.textContent = 'Используется HLS.js playback.';
        } else {
            message.textContent = 'Ваш браузер не поддерживает HLS playback.';
        }
    </script>
<?php endif; ?>
</body>
</html>
