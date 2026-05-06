<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();
$repository = app_repository();
$slug = trim((string) ($_GET['slug'] ?? ''), '/');
$category = $slug !== '' ? $repository->findCategoryBySlug($slug) : null;
$categories = $repository->categoriesWithCounts();
$videos = $category !== null ? $repository->allByCategorySlug((string) $category['slug']) : [];
$totalVideos = array_sum(array_map(static fn (array $item): int => (int) $item['videos_count'], $categories));
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($category['name'] ?? 'Категория не найдена') ?></title>
    <link rel="stylesheet" href="/assets/styles.css">
</head>
<body>
<main class="container">
    <nav class="nav">
        <a href="/index.php">Все видео</a>
        <a href="/upload.php">Загрузить видео</a>
    </nav>

    <header class="hero social-hero">
        <div>
            <p class="eyebrow">Раздел</p>
            <h1><?= e($category['name'] ?? 'Категория не найдена') ?></h1>
            <p class="muted">
                <?= e($category !== null ? 'Видео из выбранной категории.' : 'Такой категории нет в каталоге.') ?>
            </p>
        </div>
        <a class="button" href="/upload.php">Загрузить видео</a>
    </header>

    <section class="feed-layout">
        <aside class="category-sidebar">
            <p class="eyebrow">Категории</p>
            <nav class="category-menu" aria-label="Категории видео">
                <a class="category-link" href="/index.php">
                    <span>Все видео</span>
                    <strong><?= e((string) $totalVideos) ?></strong>
                </a>
                <?php foreach ($categories as $menuCategory): ?>
                    <?php $isActive = $category !== null && (string) $menuCategory['slug'] === (string) $category['slug']; ?>
                    <a class="category-link<?= $isActive ? ' active' : '' ?>" href="/category/<?= e((string) $menuCategory['slug']) ?>">
                        <span><?= e((string) $menuCategory['name']) ?></span>
                        <strong><?= e((string) $menuCategory['videos_count']) ?></strong>
                    </a>
                <?php endforeach; ?>
            </nav>
        </aside>

        <div class="feed-section">
            <?php if ($category === null): ?>
                <div class="card empty-state">
                    <h3>Категория не найдена</h3>
                    <p class="muted">Проверьте ссылку или выберите раздел из меню.</p>
                    <a class="button" href="/index.php">Вернуться в ленту</a>
                </div>
            <?php elseif ($videos === []): ?>
                <div class="card empty-state">
                    <h3>В этой категории пока нет видео</h3>
                    <p class="muted">Загрузите MP4-файл и выберите эту категорию при публикации.</p>
                    <a class="button" href="/upload.php">Загрузить видео</a>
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
                        $targetUrl = '/watch.php?id=' . urlencode($videoId);
                        $thumbnailPath = (string) ($video['thumbnail_path'] ?? '');
                        $previewPath = (string) ($video['preview_path'] ?? '');
                        $hasPreview = $isReady && $previewPath !== '';
                        $createdAt = (string) ($video['created_at'] ?? '');
                        $createdTimestamp = $createdAt !== '' ? strtotime($createdAt) : false;
                        $createdLabel = $createdTimestamp !== false ? date('d.m.y H:i', $createdTimestamp) : '';
                        $thumbnailStyle = $thumbnailPath !== '' ? "background-image: linear-gradient(180deg, transparent 0%, rgb(0 0 0 / 18%) 45%, rgb(0 0 0 / 76%) 100%), url('/" . e($thumbnailPath) . "');" : '';
                        ?>
                        <article class="feed-card">
                            <a class="feed-poster<?= $thumbnailPath !== '' ? ' has-thumbnail' : '' ?>" href="<?= e($targetUrl) ?>" aria-label="<?= e($isReady ? 'Смотреть видео' : 'Открыть статус обработки') ?>" style="<?= $thumbnailStyle ?>">
                                <?php if ($hasPreview): ?>
                                    <video class="feed-preview-video" src="/<?= e($previewPath) ?>" muted loop playsinline preload="metadata"></video>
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
