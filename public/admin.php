<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

ensure_app_directories();

$repository = app_repository();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'drop_stuck') {
        $stuck = $repository->findByStatuses(['queued', 'processing']);
        $dropped = 0;
        foreach ($stuck as $video) {
            delete_video_storage_artifacts($video);
            if ($repository->delete((string) ($video['id'] ?? ''))) {
                $dropped++;
            }
        }

        header('Location: admin.php?dropped=' . $dropped, true, 303);
        exit;
    }

    if ($action === 'delete_one') {
        $videoId = trim((string) ($_POST['video_id'] ?? ''));
        if ($videoId !== '' && preg_match('/^[a-f0-9]{16}$/i', $videoId) === 1) {
            $video = $repository->find($videoId);
            if ($video !== null) {
                delete_video_storage_artifacts($video);
                $repository->delete($videoId);
            }
        }

        header('Location: admin.php?deleted_one=1', true, 303);
        exit;
    }
}

$droppedParam = $_GET['dropped'] ?? null;
$droppedFlash = is_numeric($droppedParam) ? (int) $droppedParam : null;
$deletedOneFlash = isset($_GET['deleted_one']) && $_GET['deleted_one'] === '1';

$stuckVideos = $repository->findByStatuses(['queued', 'processing']);
$allVideos = $repository->all();
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Админ — VideoHub</title>
    <link rel="stylesheet" href="assets/styles.css">
</head>
<body>
<main class="container">
    <nav class="nav">
        <a href="index.php">Список видео</a>
        <span aria-hidden="true"> · </span>
        <a href="upload.php">Загрузить видео</a>
    </nav>

    <header class="hero social-hero">
        <div>
            <p class="eyebrow">Админка</p>
            <h1>Админка</h1>
            <p class="muted">Сброс зависших в очереди/обработке и полный список роликов с удалением по одному. Удаление снимает запись из базы и файлы оригинала, HLS, превью и thumbnail.</p>
        </div>
    </header>

    <?php if ($droppedFlash !== null): ?>
        <div class="card">
            <p>Удалено записей (зависшие): <strong><?= e((string) $droppedFlash) ?></strong></p>
        </div>
    <?php endif; ?>

    <?php if ($deletedOneFlash): ?>
        <div class="card">
            <p>Видео удалено.</p>
        </div>
    <?php endif; ?>

    <h2 style="margin: 0 0 0.75rem;">Зависшие видео</h2>

    <?php if ($stuckVideos === []): ?>
        <div class="card empty-state">
            <h3>Нет роликов в очереди или обработке</h3>
            <p class="muted">Все задачи завершены или ещё не созданы.</p>
            <a class="button" href="index.php">На главную</a>
        </div>
    <?php else: ?>
        <section class="card">
            <p class="muted" style="margin-top: 0;">Статусы «в очереди» и «обработка».</p>
            <form method="post" action="admin.php" onsubmit="return confirm('Удалить все видео в статусе «в очереди» и «обработка»? Файлы на диске будут удалены без восстановления.');">
                <input type="hidden" name="action" value="drop_stuck">
                <p class="muted" style="margin-bottom: 1rem;">Найдено: <strong><?= e((string) count($stuckVideos)) ?></strong></p>
                <button type="submit" class="button">Сбросить все зависшие</button>
            </form>

            <div style="margin-top: 2rem; overflow-x: auto;">
                <table class="admin-table" style="width: 100%; border-collapse: collapse;">
                    <thead>
                        <tr>
                            <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);">ID</th>
                            <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);">Название</th>
                            <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);">Статус</th>
                            <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);">%</th>
                            <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);">Создано</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($stuckVideos as $video): ?>
                            <?php
                            $status = (string) ($video['status'] ?? '');
                            $createdAt = (string) ($video['created_at'] ?? '');
                            $createdTs = $createdAt !== '' ? strtotime($createdAt) : false;
                            $createdLabel = $createdTs !== false ? date('d.m.y H:i', $createdTs) : '';
                            ?>
                            <tr>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); font-family: monospace; font-size: 0.85rem;"><?= e((string) ($video['id'] ?? '')) ?></td>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%);"><?= e((string) ($video['title'] ?? '')) ?></td>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%);"><?= e(status_label($status)) ?></td>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right;"><?= e((string) ((int) ($video['progress_percent'] ?? 0))) ?></td>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%);"><?= e($createdLabel) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <section class="card" style="margin-top: 2rem;">
        <h2 style="margin-top: 0;">Все видео</h2>
        <p class="muted" style="margin-bottom: 1rem;">Всего: <strong><?= e((string) count($allVideos)) ?></strong></p>

        <?php if ($allVideos === []): ?>
            <p class="muted">В базе пока нет роликов.</p>
        <?php else: ?>
            <div style="overflow-x: auto;">
                <table class="admin-table" style="width: 100%; border-collapse: collapse;">
                    <thead>
                        <tr>
                            <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);">ID</th>
                            <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);">Название</th>
                            <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);">Статус</th>
                            <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);">%</th>
                            <th style="text-align: left; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);">Создано</th>
                            <th style="text-align: right; padding: 0.5rem; border-bottom: 1px solid var(--border, #333);"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allVideos as $video): ?>
                            <?php
                            $rowId = (string) ($video['id'] ?? '');
                            $rowTitle = (string) ($video['title'] ?? '');
                            $status = (string) ($video['status'] ?? '');
                            $createdAt = (string) ($video['created_at'] ?? '');
                            $createdTs = $createdAt !== '' ? strtotime($createdAt) : false;
                            $createdLabel = $createdTs !== false ? date('d.m.y H:i', $createdTs) : '';
                            $confirmMessage = 'Удалить видео «' . $rowTitle . '» (' . $rowId . ')? Файлы на диске будут удалены без восстановления.';
                            $confirmJson = json_encode($confirmMessage, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                            ?>
                            <tr>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); font-family: monospace; font-size: 0.85rem;"><?= e($rowId) ?></td>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%);"><?= e($rowTitle) ?></td>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%);"><?= e(status_label($status)) ?></td>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right;"><?= e((string) ((int) ($video['progress_percent'] ?? 0))) ?></td>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%);"><?= e($createdLabel) ?></td>
                                <td style="padding: 0.5rem; border-bottom: 1px solid rgb(255 255 255 / 8%); text-align: right;">
                                    <form method="post" action="admin.php" style="display: inline;" onsubmit="return confirm(<?= $confirmJson ?>);">
                                        <input type="hidden" name="action" value="delete_one">
                                        <input type="hidden" name="video_id" value="<?= e($rowId) ?>">
                                        <button type="submit" class="button button-danger" style="font-size: 0.85rem; padding: 0.35rem 0.65rem;">Удалить</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
