<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();
$repository = app_repository();
$videos = $repository->all();
$categories = $repository->categoriesWithCounts();
$totalVideos = array_sum(array_map(static fn (array $category): int => (int) $category['videos_count'], $categories));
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
    <header class="hero social-hero">
        <div>
            <p class="eyebrow">PHP 8 + RabbitMQ + Python worker + HLS.js</p>
            <h1>VideoHub</h1>
            <p class="muted">Загружайте видео, следите за обработкой и смотрите готовые HLS-ролики в формате социальной ленты.</p>
        </div>
        <div style="display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center;">
            <a class="button" href="upload.php">Загрузить видео</a>
            <a class="muted" href="admin.php" style="font-size: 0.9rem;">Админ</a>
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
                    <a class="category-link" href="/category/<?= e((string) $category['slug']) ?>">
                        <span><?= e((string) $category['name']) ?></span>
                        <strong><?= e((string) $category['videos_count']) ?></strong>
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
                        $status = (string) ($video['status'] ?? 'unknown');
                        $videoId = (string) ($video['id'] ?? '');
                        $title = (string) ($video['title'] ?? 'Untitled');
                        $categoryName = (string) ($video['category_name'] ?? 'Без категории');
                        $categorySlug = (string) ($video['category_slug'] ?? '');
                        $isReady = $status === 'ready';
                        $targetUrl = 'watch.php?id=' . urlencode($videoId);
                        $thumbnailPath = (string) ($video['thumbnail_path'] ?? '');
                        $previewPath = (string) ($video['preview_path'] ?? '');
                        $hasPreview = $isReady && $previewPath !== '';
                        $createdAt = (string) ($video['created_at'] ?? '');
                        $createdTimestamp = $createdAt !== '' ? strtotime($createdAt) : false;
                        $createdLabel = $createdTimestamp !== false ? date('d.m.y H:i', $createdTimestamp) : '';
                        $thumbnailStyle = $thumbnailPath !== '' ? "background-image: linear-gradient(180deg, transparent 0%, rgb(0 0 0 / 18%) 45%, rgb(0 0 0 / 76%) 100%), url('" . e($thumbnailPath) . "');" : '';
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
                                    <span class="poster-status"><?= e(status_label($status)) ?></span>
                                <?php endif; ?>
                            </a>

                            <div class="feed-content">
                                <div class="feed-copy">
                                    <?php if ($categorySlug !== ''): ?>
                                        <a class="category-pill" href="/category/<?= e($categorySlug) ?>"><?= e($categoryName) ?></a>
                                    <?php else: ?>
                                        <span class="category-pill"><?= e($categoryName) ?></span>
                                    <?php endif; ?>
                                    <h3><?= e($title) ?></h3>
                                    <?php if ($createdLabel !== ''): ?>
                                        <p class="feed-meta"><?= e($createdLabel) ?></p>
                                    <?php endif; ?>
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