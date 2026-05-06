<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();
$repository = app_repository();
$slug = trim((string) ($_GET['slug'] ?? ''), '/');
$category = $slug !== '' ? $repository->findCategoryBySlug($slug) : null;
$categories = $repository->categoriesWithCounts();
$videos = $category !== null ? $repository->allByCategorySlug($category->slug) : [];
$totalVideos = array_sum(array_map(static fn (Category $item): int => $item->videosCount, $categories));
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($category !== null ? $category->name : 'Категория не найдена') ?></title>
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
            <h1><?= e($category !== null ? $category->name : 'Категория не найдена') ?></h1>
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
                    <?php $isActive = $category !== null && $menuCategory->slug === $category->slug; ?>
                    <a class="category-link<?= $isActive ? ' active' : '' ?>" href="/category/<?= e($menuCategory->slug) ?>">
                        <span><?= e($menuCategory->name) ?></span>
                        <strong><?= e((string) $menuCategory->videosCount) ?></strong>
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
                        $isReady = $video->isReady();
                        $targetUrl = '/watch.php?id=' . urlencode($video->id);
                        $thumbnailPath = $video->thumbnailPath ?? '';
                        $previewPath = $video->previewPath ?? '';
                        $hasPreview = $isReady && $previewPath !== '';
                        $createdLabel = $video->createdAt->format('d.m.y H:i');
                        $thumbnailStyle = $thumbnailPath !== '' ? "background-image: linear-gradient(180deg, transparent 0%, rgb(0 0 0 / 18%) 45%, rgb(0 0 0 / 76%) 100%), url('/" . e($thumbnailPath) . "');" : '';
                        $categorySlug = $video->categorySlug ?? '';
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
