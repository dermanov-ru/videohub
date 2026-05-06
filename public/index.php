<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();
$repository = app_repository();
$videos = $repository->all();
$categories = $repository->categoriesWithCounts();
$totalVideos = array_sum(array_map(static fn (Category $category): int => $category->videosCount, $categories));
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>VideoHub</title>
    <link rel="stylesheet" href="assets/styles.css">
</head>
<body>
<main class="container">
    <div class="hero-tech-block hero-tech-block-full">
        <p class="eyebrow">PHP 8.5 + RabbitMQ + Python worker + Go uploader + HLS.js</p>
        <p class="hero-arch-overview muted">
            PHP-приложение отдаёт UI и REST-подобные точки, хранит метаданные в MySQL и кладёт задачи конвертации в очередь RabbitMQ; Python worker асинхронно забирает job, прогоняет FFmpeg (HLS, превью, постер) и обновляет статус ролика в базе.
            В браузере готовый поток воспроизводится через HLS.js (или нативный HLS), отдельно считаются уникальные просмотры.
        </p>
    </div>

    <header class="hero social-hero">
        <div>
            <h1>VideoHub</h1>
            <p class="muted">Загружайте видео, следите за обработкой и смотрите готовые HLS-ролики в формате социальной ленты.</p>
        </div>
        <div style="display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center;">
            <a class="button" href="upload.php">Загрузить видео</a>
        </div>
    </header>

    <section class="feed-layout">
        <aside class="category-sidebar">
            <p class="eyebrow">Категории</p>
            <nav class="category-menu" aria-label="Категории видео">
                <a class="category-link active" href="index.php">
                    <span>Все видео</span>
                    <strong><?= e((string) $totalVideos) ?></strong>
                </a>
                <?php foreach ($categories as $category): ?>
                    <a class="category-link" href="/category/<?= e($category->slug) ?>">
                        <span><?= e($category->name) ?></span>
                        <strong><?= e((string) $category->videosCount) ?></strong>
                    </a>
                <?php endforeach; ?>
            </nav>
        </aside>

        <div class="feed-section">
            <?php if ($videos === []): ?>
                <div class="card empty-state">
                    <h3>Пока нет загруженных видео</h3>
                    <p class="muted">Добавьте первый MP4-файл, и он появится в этой ленте после постановки в очередь.</p>
                    <a class="button" href="upload.php">Загрузить видео</a>
                </div>
            <?php else: ?>
                <div class="social-feed">
                    <?php foreach ($videos as $video): ?>
                        <?php
                        $isReady = $video->isReady();
                        $targetUrl = $video->watchUrl();
                        $thumbnailPath = $video->thumbnailPath ?? '';
                        $previewPath = $video->previewPath ?? '';
                        $hasPreview = $isReady && $previewPath !== '';
                        $createdLabel = $video->createdAt->format('d.m.y H:i');
                        $thumbnailStyle = $thumbnailPath !== '' ? "background-image: linear-gradient(180deg, transparent 0%, rgb(0 0 0 / 18%) 45%, rgb(0 0 0 / 76%) 100%), url('" . e($thumbnailPath) . "');" : '';
                        $categorySlug = $video->categorySlug ?? '';
                        ?>
                        <article class="feed-card">
                            <a class="feed-poster<?= $thumbnailPath !== '' ? ' has-thumbnail' : '' ?>" href="<?= e($targetUrl) ?>" aria-label="<?= e($isReady ? 'Смотреть видео' : 'Открыть статус обработки') ?>" style="<?= $thumbnailStyle ?>">
                                <?php if ($hasPreview): ?>
                                    <video class="feed-preview-video" src="<?= e($previewPath) ?>" muted loop playsinline preload="metadata"></video>
                                <?php endif; ?>
                                <span class="poster-glow"></span>
                                <?php if ($isReady): ?>
                                    <span class="poster-play" aria-hidden="true"></span>
                                <?php else: ?>
                                    <span class="poster-processing" aria-hidden="true"></span>
                                    <span class="poster-status"><?= e($video->status->label()) ?></span>
                                <?php endif; ?>
                            </a>

                            <div class="feed-content">
                                <div class="feed-copy">
                                    <?php if ($categorySlug !== ''): ?>
                                        <a class="category-pill" href="/category/<?= e($categorySlug) ?>"><?= e($video->categoryName) ?></a>
                                    <?php else: ?>
                                        <span class="category-pill"><?= e($video->categoryName) ?></span>
                                    <?php endif; ?>
                                    <h3><?= e($video->title) ?></h3>
                                    <div class="feed-meta-row">
                                        <span class="feed-meta-views" aria-label="Просмотры"><span class="feed-meta-views-icon" aria-hidden="true">👁</span><?= e((string) $video->viewsCount) ?></span>
                                        <span class="feed-meta-date"><?= e($createdLabel) ?></span>
                                        <span class="feed-meta-duration" aria-label="Длительность <?= e($video->durationCompactLabel()) ?>"><span class="feed-meta-duration-icon" aria-hidden="true">🕐</span><?= e($video->durationCompactLabel()) ?></span>
                                    </div>
                                </div>
                            </div>

                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
</main>
<script>
    document.querySelectorAll('.feed-poster .feed-preview-video').forEach((video) => {
        const poster = video.closest('.feed-poster');
        if (poster === null) {
            return;
        }

        const playPreview = () => {
            video.play().catch(() => {});
        };
        const stopPreview = () => {
            video.pause();
            video.currentTime = 0;
        };

        poster.addEventListener('mouseenter', playPreview);
        poster.addEventListener('focus', playPreview);
        poster.addEventListener('mouseleave', stopPreview);
        poster.addEventListener('blur', stopPreview);
    });
</script>
</body>
</html>