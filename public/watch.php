<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();

$repository = app_repository();
$id = (string) ($_GET['id'] ?? '');
$video = $id !== '' ? $repository->find($id) : null;
$playlistUrl = $video !== null ? $video->hlsPlaylistPath : '';
$isReady = $video !== null && $video->status === VideoStatus::Ready && $playlistUrl !== '';
$shouldPoll = $video !== null && match ($video->status) {
    VideoStatus::Queued, VideoStatus::Processing => true,
    default => false,
};
$progressPercent = $isReady ? 100 : ($video !== null ? $video->clampedProgress() : 0);
$viewsCount = $video !== null ? $repository->countViews($video->id) : 0;
$originalUrl = $video !== null ? $video->originalPath : '';
$downloadName = $video !== null ? $video->originalFilename : 'video.mp4';
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($video !== null ? $video->title : 'Видео не найдено') ?></title>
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
            <h1 class="watch-title"><?= e($video->title) ?></h1>
            <div class="alert warning status-panel" data-video-id="<?= e($video->id) ?>">
                <span>Видео сейчас имеет статус: <strong id="status-label"><?= e($video->status->label()) ?></strong>.</span>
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
                <?php if ($shouldPoll): ?>
                    <p class="processing-eta muted" id="processing-eta"><?= e($video->status === VideoStatus::Queued
                        ? 'Ориентировочное время появится после старта обработки: оно зависит от очереди и длины ролика.'
                        : 'Считаем ориентировочное время остатка…') ?></p>
                <?php endif; ?>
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
            <p class="watch-detail-stats muted">
                Оригинал: <?= e($video->originalSizeLabel()) ?><br>
                Обработка: <?= e($video->processingDurationLabel()) ?><br>
                Сегментов HLS: <?= e($video->hlsSegmentCountLabel()) ?>
            </p>

            <?php if ($video->ffmpegLog !== ''): ?>
                <details open id="ffmpeg-log-details">
                    <summary>FFmpeg log</summary>
                    <pre id="ffmpeg-log"><?= e($video->ffmpegLog) ?></pre>
                </details>
            <?php else: ?>
                <details id="ffmpeg-log-details" hidden>
                    <summary>FFmpeg log</summary>
                    <pre id="ffmpeg-log"></pre>
                </details>
            <?php endif; ?>
        <?php else: ?>
            <h1 class="watch-title"><?= e($video->title) ?></h1>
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
            <p class="watch-detail-stats muted">
                Оригинал: <?= e($video->originalSizeLabel()) ?><br>
                Обработка: <?= e($video->processingDurationLabel()) ?><br>
                Сегментов HLS: <?= e($video->hlsSegmentCountLabel()) ?>
            </p>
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
        const videoId = <?= json_encode($video->id, JSON_UNESCAPED_SLASHES) ?>;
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
        const etaEl = document.getElementById('processing-eta');
        const videoId = statusPanel.dataset.videoId;
        const pollIntervalMs = 3000;

        function formatEtaRounded(seconds) {
            if (!Number.isFinite(seconds) || seconds <= 0) {
                return null;
            }
            const s = Math.round(seconds);
            if (s < 45) {
                return `~${Math.max(5, s)} с`;
            }
            if (s < 90) {
                return '~1 мин';
            }
            const minutes = Math.round(s / 60);
            if (minutes < 60) {
                return `~${minutes} мин`;
            }
            const h = Math.floor(s / 3600);
            const restMin = Math.round((s % 3600) / 60);
            if (restMin === 0) {
                return `~${h} ч`;
            }

            return `~${h} ч ${restMin} мин`;
        }

        function heuristicTotalSeconds(durationSec, sizeBytes) {
            const base = 25 + 0.22 * durationSec;
            let extra = 0;
            if (sizeBytes > 500 * 1024 * 1024) {
                extra += 120;
            } else if (sizeBytes > 100 * 1024 * 1024) {
                extra += 40;
            }

            return Math.max(30, base + extra);
        }

        function computeEtaText(data, nowMs) {
            if (data.status === 'queued') {
                return 'В очереди: ориентировочное время появится после старта обработки (зависит от загрузки сервера и длины ролика).';
            }
            if (data.status !== 'processing') {
                return '';
            }

            const p = Number(data.progress_percent);
            const startedRaw = data.processing_started_at;
            const started = startedRaw ? Date.parse(startedRaw) : NaN;
            const dur = data.duration_seconds != null ? Number(data.duration_seconds) : null;
            const sizeBytes = data.original_size_bytes != null ? Number(data.original_size_bytes) : 0;

            let linearEta = null;
            if (Number.isFinite(started) && p >= 8) {
                const elapsedSec = (nowMs - started) / 1000;
                if (elapsedSec > 3) {
                    const pEff = Math.max(p, 8);
                    linearEta = elapsedSec * (100 - p) / pEff;
                }
            }

            let heuristicEta = null;
            if (dur != null && dur > 0 && p < 100) {
                const total = heuristicTotalSeconds(dur, sizeBytes);
                heuristicEta = total * (100 - p) / 100;
            }

            let etaSec = null;
            if (linearEta != null && heuristicEta != null) {
                etaSec = Math.max(linearEta, heuristicEta);
            } else {
                etaSec = linearEta ?? heuristicEta;
            }

            if (etaSec == null || !Number.isFinite(etaSec)) {
                if (p < 8) {
                    return 'Ориентировочное время станет понятнее, когда прогресс вырастет (кодирование только началось).';
                }

                return 'Ориентировочное время сейчас сложно оценить — подсказка обновится на следующих шагах.';
            }

            const capped = Math.min(etaSec, 6 * 3600);
            const formatted = formatEtaRounded(capped);
            if (!formatted) {
                return 'Ориентировочное время сейчас сложно оценить — подсказка обновится на следующих шагах.';
            }

            return `Примерно осталось: ${formatted} (ориентировочно: прогресс распределён неравномерно).`;
        }

        function updateEta(data) {
            if (!etaEl) {
                return;
            }
            etaEl.textContent = computeEtaText(data, Date.now());
        }

        async function pollStatus() {
            const response = await fetch(`status.php?id=${encodeURIComponent(videoId)}`, {cache: 'no-store'});
            if (!response.ok) {
                window.setTimeout(pollStatus, pollIntervalMs);

                return;
            }

            const data = await response.json();
            statusLabel.textContent = data.label;
            progressBar.value = data.progress_percent;
            progressPercent.textContent = `${data.progress_percent}%`;

            if (data.status === 'ready') {
                if (etaEl) {
                    etaEl.textContent = '';
                }
                progressDetails.textContent = 'Готово. Открываем player...';
                window.location.reload();

                return;
            }

            if (data.status === 'failed') {
                if (etaEl) {
                    etaEl.textContent = '';
                }
                statusPanel.classList.remove('warning');
                statusPanel.classList.add('error');
                progressDetails.textContent = 'Обработка завершилась ошибкой.';
                logOutput.textContent = data.ffmpeg_log || 'Worker failed without log output.';
                logDetails.hidden = false;

                return;
            }

            updateEta(data);
            window.setTimeout(pollStatus, pollIntervalMs);
        }

        void pollStatus();
    </script>
<?php endif; ?>
</body>
</html>
