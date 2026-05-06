<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();

$repository = app_repository();
$id = (string) ($_GET['id'] ?? '');
$video = $id !== '' ? $repository->find($id) : null;
$playlistUrl = $video !== null ? (string) ($video['hls_playlist_path'] ?? '') : '';
$isReady = $video !== null && ($video['status'] ?? '') === 'ready' && $playlistUrl !== '';
$shouldPoll = $video !== null && in_array(($video['status'] ?? ''), ['queued', 'processing'], true);
$progressPercent = $isReady ? 100 : max(0, min(100, (int) ($video['progress_percent'] ?? 0)));
$viewsCount = $video !== null ? $repository->countViews((string) ($video['id'] ?? '')) : 0;
$originalUrl = $video !== null ? (string) ($video['original_path'] ?? '') : '';
$downloadName = $video !== null ? (string) ($video['original_filename'] ?? 'video.mp4') : 'video.mp4';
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
            <h1 class="watch-title"><?= e((string) ($video['title'] ?? 'Видео')) ?></h1>
            <div class="alert warning status-panel" data-video-id="<?= e((string) ($video['id'] ?? '')) ?>">
                <span>Видео сейчас имеет статус: <strong id="status-label"><?= e(status_label((string) ($video['status'] ?? 'unknown'))) ?></strong>.</span>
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
            <div class="watch-actions">
                <div class="watch-action">
                    <span class="watch-action-icon" aria-hidden="true">👁</span>
                    <span>Просмотры</span>
                    <strong><?= e((string) $viewsCount) ?></strong>
                </div>
                <?php if ($originalUrl !== ''): ?>
                    <a class="watch-action" href="<?= e($originalUrl) ?>" download="<?= e($downloadName) ?>">
                        <span class="watch-action-icon" aria-hidden="true">↓</span>
                        <span>Оригинал</span>
                        <strong>Скачать</strong>
                    </a>
                <?php endif; ?>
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
        <?php else: ?>
            <h1 class="watch-title"><?= e((string) ($video['title'] ?? 'Видео')) ?></h1>
            <video id="player" controls playsinline></video>
            <div class="watch-actions">
                <div class="watch-action">
                    <span class="watch-action-icon" aria-hidden="true">👁</span>
                    <span>Просмотры</span>
                    <strong id="views-count"><?= e((string) $viewsCount) ?></strong>
                </div>
                <?php if ($originalUrl !== ''): ?>
                    <a class="watch-action" href="<?= e($originalUrl) ?>" download="<?= e($downloadName) ?>">
                        <span class="watch-action-icon" aria-hidden="true">↓</span>
                        <span>Оригинал</span>
                        <strong>Скачать</strong>
                    </a>
                <?php endif; ?>
            </div>
            <p id="player-message" class="muted"></p>
        <?php endif; ?>
    </section>
</main>

<?php if ($isReady): ?>
    <script>
        const video = document.getElementById('player');
        const message = document.getElementById('player-message');
        const viewsCount = document.getElementById('views-count');
        const source = <?= json_encode($playlistUrl, JSON_UNESCAPED_SLASHES) ?>;
        const videoId = <?= json_encode((string) ($video['id'] ?? ''), JSON_UNESCAPED_SLASHES) ?>;
        const viewedStorageKey = `videoDemo:viewed:${videoId}`;
        const viewerStorageKey = 'videoDemo:viewerKey';

        if (video.canPlayType('application/vnd.apple.mpegurl')) {
            video.src = source;
        } else if (window.Hls && Hls.isSupported()) {
            const hls = new Hls();
            hls.loadSource(source);
            hls.attachMedia(video);
            message.textContent = 'Используется HLS.js playback.';
        } else {
            message.textContent = 'Ваш браузер не поддерживает HLS playback.';
        }

        function viewerKey() {
            const existing = window.localStorage.getItem(viewerStorageKey);
            if (existing) {
                return existing;
            }

            const randomPart = window.crypto && window.crypto.randomUUID
                ? window.crypto.randomUUID().replaceAll('-', '')
                : `${Date.now()}${Math.random()}`.replace(/\D/g, '');
            const key = `viewer_${randomPart}`.slice(0, 128);
            window.localStorage.setItem(viewerStorageKey, key);

            return key;
        }

        async function recordViewOnce() {
            if (window.localStorage.getItem(viewedStorageKey)) {
                return;
            }

            const body = new URLSearchParams({
                video_id: videoId,
                viewer_key: viewerKey(),
            });

            const response = await fetch('view.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body,
            });

            if (!response.ok) {
                return;
            }

            const data = await response.json();
            window.localStorage.setItem(viewedStorageKey, '1');
            if (viewsCount && typeof data.views_count !== 'undefined') {
                viewsCount.textContent = data.views_count;
            }
        }

        video.addEventListener('play', () => {
            recordViewOnce().catch(() => {});
        }, {once: true});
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
        const pollIntervalMs = 5000;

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

            window.setTimeout(pollStatus, pollIntervalMs);
        }

        window.setTimeout(pollStatus, pollIntervalMs);
    </script>
<?php endif; ?>
</body>
</html>
