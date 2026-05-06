<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();
$repository = app_repository();
$id = (string) ($_GET['id'] ?? '');
$video = $id !== '' ? $repository->find($id) : null;
$otherVideos = array_values(array_filter(
    $repository->all(),
    static fn (array $item): bool => (string) ($item['id'] ?? '') !== $id
));
$playlistUrl = $video !== null ? (string) ($video['hls_playlist_path'] ?? '') : '';
$isReady = $video !== null && ($video['status'] ?? '') === 'ready' && $playlistUrl !== '';
$shouldPoll = $video !== null && in_array(($video['status'] ?? ''), ['queued', 'processing'], true);
$progressPercent = $isReady ? 100 : max(0, min(100, (int) ($video['progress_percent'] ?? 0)));
$status = $video !== null ? (string) ($video['status'] ?? 'unknown') : 'unknown';
$title = $video !== null ? (string) ($video['title'] ?? 'Видео') : 'Видео не найдено';
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?></title>
    <link rel="stylesheet" href="assets/styles.css">
    <script src="https://cdn.jsdelivr.net/npm/hls.js@latest"></script>
</head>
<body>
<main class="container">
    <nav class="nav">
        <a href="index.php">Список видео</a>
        <a href="upload.php">Загрузить ещё</a>
    </nav>

    <header class="hero social-hero watch-hero">
        <div>
            <p class="eyebrow">Video details</p>
            <h1><?= e($title) ?></h1>
            <?php if ($video !== null): ?>
                <p class="muted"><?= e((string) ($video['original_filename'] ?? 'unknown.mp4')) ?></p>
            <?php else: ?>
                <p class="muted">Проверьте ссылку или вернитесь к списку видео.</p>
            <?php endif; ?>
        </div>
        <?php if ($video !== null): ?>
            <span class="status status-<?= e($status) ?>"><?= e(status_label($status)) ?></span>
        <?php endif; ?>
    </header>

    <?php if ($video === null): ?>
        <section class="card empty-state">
            <h2>Видео не найдено</h2>
            <p class="muted">Такого ролика нет в локальном JSON-хранилище.</p>
            <a class="button" href="index.php">Вернуться в ленту</a>
        </section>
    <?php else: ?>
        <section class="watch-layout">
            <article class="watch-player-card">
                <?php if (!$isReady): ?>
                    <div class="watch-status-card">
                        <span class="poster-label"><?= e(status_label($status)) ?></span>
                        <h2>Видео готовится к просмотру</h2>
                        <div class="alert warning status-panel" data-video-id="<?= e((string) ($video['id'] ?? '')) ?>">
                            Видео сейчас имеет статус:
                            <strong id="status-label"><?= e(status_label($status)) ?></strong>.
                            <?php if ($shouldPoll): ?>
                                <span class="muted">Страница обновится автоматически, когда HLS будет готов.</span>
                            <?php endif; ?>
                        </div>

                        <div class="processing-progress" id="processing-progress">
                            <div class="upload-progress-header">
                                <span id="processing-progress-label">Прогресс обработки</span>
                                <strong id="processing-progress-percent"><?= e((string) $progressPercent) ?>%</strong>
                            </div>
                            <progress id="processing-progress-bar" value="<?= e((string) $progressPercent) ?>" max="100"></progress>
                            <p class="muted" id="processing-progress-details">
                                <?= e($shouldPoll ? 'Worker обновляет прогресс по мере обработки видео.' : 'Обработка завершена или остановлена.') ?>
                            </p>
                        </div>

                        <?php if (($video['ffmpeg_log'] ?? '') !== ''): ?>
                            <details open id="ffmpeg-log-details">
                                <summary>FFmpeg log</summary>
                                <pre id="ffmpeg-log"><?= e((string) $video['ffmpeg_log']) ?></pre>
                            </details>
                        <?php else: ?>
                            <details id="ffmpeg-log-details" hidden>
                                <summary>FFmpeg log</summary>
                                <pre id="ffmpeg-log"></pre>
                            </details>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <video id="player" controls playsinline></video>
                    <p id="player-message" class="muted watch-player-message"></p>
                <?php endif; ?>
            </article>

            <aside class="watch-info-card">
                <span class="status status-<?= e($status) ?>"><?= e(status_label($status)) ?></span>
                <h2><?= e($title) ?></h2>
                <p class="muted">Загружено: <?= e((string) ($video['created_at'] ?? '')) ?></p>
                <div class="feed-actions" aria-label="Социальные действия">
                    <button type="button" class="social-action" disabled>
                        <span>Like</span>
                        <strong>Нравится</strong>
                    </button>
                    <button type="button" class="social-action" disabled>
                        <span>Share</span>
                        <strong>Поделиться</strong>
                    </button>
                </div>
            </aside>
        </section>

        <section class="comments-card">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">Комментарии</p>
                    <h2>Обсуждение</h2>
                </div>
                <p class="muted">Заглушка будущего раздела</p>
            </div>
            <div class="comment-placeholder">
                <strong>Комментарии появятся позже</strong>
                <p class="muted">Здесь можно будет вывести форму добавления комментария, список сообщений, реакции и модерацию.</p>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($otherVideos !== []): ?>
        <section class="feed-section">
            <div class="section-heading">
                <div>
                    <p class="eyebrow">Смотрите также</p>
                    <h2>Другие видео</h2>
                </div>
                <a class="button" href="index.php">Вся лента</a>
            </div>

            <div class="social-feed related-feed">
                <?php foreach ($otherVideos as $relatedVideo): ?>
                    <?php
                    $relatedStatus = (string) ($relatedVideo['status'] ?? 'unknown');
                    $relatedId = (string) ($relatedVideo['id'] ?? '');
                    $relatedTitle = (string) ($relatedVideo['title'] ?? 'Untitled');
                    $relatedIsReady = $relatedStatus === 'ready';
                    $relatedTargetUrl = 'watch.php?id=' . urlencode($relatedId);
                    $relatedThumbnailPath = (string) ($relatedVideo['thumbnail_path'] ?? '');
                    $relatedThumbnailStyle = $relatedThumbnailPath !== '' ? "background-image: linear-gradient(180deg, transparent 0%, rgb(0 0 0 / 18%) 45%, rgb(0 0 0 / 76%) 100%), url('" . e($relatedThumbnailPath) . "');" : '';
                    ?>
                    <article class="feed-card">
                        <a class="feed-poster<?= $relatedThumbnailPath !== '' ? ' has-thumbnail' : '' ?>" href="<?= e($relatedTargetUrl) ?>" aria-label="<?= e($relatedIsReady ? 'Смотреть видео' : 'Открыть статус обработки') ?>" style="<?= $relatedThumbnailStyle ?>">
                            <span class="poster-glow"></span>
                            <span class="poster-label"><?= e($relatedIsReady ? 'HLS ready' : status_label($relatedStatus)) ?></span>
                            <span class="poster-play"><?= e($relatedIsReady ? 'Play' : 'Status') ?></span>
                        </a>

                        <div class="feed-content">
                            <div class="feed-copy">
                                <span class="status status-<?= e($relatedStatus) ?>"><?= e(status_label($relatedStatus)) ?></span>
                                <h3><?= e($relatedTitle) ?></h3>
                                <p class="feed-meta">Загружено: <?= e((string) ($relatedVideo['created_at'] ?? '')) ?></p>
                            </div>

                            <div class="feed-actions" aria-label="Социальные действия">
                                <a class="social-action primary-action" href="<?= e($relatedTargetUrl) ?>">
                                    <span><?= e($relatedIsReady ? 'Watch' : 'Status') ?></span>
                                    <strong><?= e($relatedIsReady ? 'Смотреть' : 'Статус') ?></strong>
                                </a>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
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
<?php elseif ($shouldPoll): ?>
    <script>
        const statusPanel = document.querySelector('.status-panel');
        const statusLabel = document.getElementById('status-label');
        const logDetails = document.getElementById('ffmpeg-log-details');
        const logOutput = document.getElementById('ffmpeg-log');
        const progressBar = document.getElementById('processing-progress-bar');
        const progressPercent = document.getElementById('processing-progress-percent');
        const progressDetails = document.getElementById('processing-progress-details');
        const videoId = statusPanel.dataset.videoId;

        async function pollStatus() {
            const response = await fetch(`status.php?id=${encodeURIComponent(videoId)}`, {cache: 'no-store'});
            if (!response.ok) {
                return;
            }

            const data = await response.json();
            statusLabel.textContent = data.label;
            progressBar.value = data.progress_percent;
            progressPercent.textContent = `${data.progress_percent}%`;

            if (data.status === 'ready') {
                progressDetails.textContent = 'Готово. Открываем player...';
                window.location.reload();
                return;
            }

            if (data.status === 'failed') {
                statusPanel.classList.remove('warning');
                statusPanel.classList.add('error');
                progressDetails.textContent = 'Обработка завершилась ошибкой.';
                logOutput.textContent = data.ffmpeg_log || 'Worker failed without log output.';
                logDetails.hidden = false;
                return;
            }

            window.setTimeout(pollStatus, 2000);
        }

        window.setTimeout(pollStatus, 2000);
    </script>
<?php endif; ?>
</body>
</html>
