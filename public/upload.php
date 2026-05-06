<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

ensure_app_directories();

$repository = app_repository();
$categories = $repository->categoriesWithCounts();
$errors = [];
$maxUploadBytes = UploadLimits::MAX_BYTES;
$maxUploadSizeLabel = UploadLimits::LABEL;
$isAjaxUpload = strcasecmp((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest') === 0;

/**
 * @param array<string, mixed> $payload
 */
function upload_json_response(int $statusCode, array $payload): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $file = $_FILES['video'] ?? null;
    $title = trim((string) ($_POST['title'] ?? ''));
    $categoryId = (int) ($_POST['category_id'] ?? 0);
    $categoryIds = array_map(static fn (Category $category): int => $category->id, $categories);

    if (!is_array($file)) {
        $errors[] = 'Выберите MP4-файл для загрузки.';
    } elseif (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errors[] = UploadError::fromCode((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE))->message();
    } elseif (!is_uploaded_file((string) $file['tmp_name'])) {
        $errors[] = 'Файл не прошёл проверку загрузки.';
    } elseif ((int) $file['size'] > $maxUploadBytes) {
        $errors[] = 'Файл превышает лимит ' . $maxUploadSizeLabel . '.';
    } else {
        $originalName = (string) $file['name'];
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $mimeType = function_exists('mime_content_type') ? (string) mime_content_type((string) $file['tmp_name']) : '';

        if ($extension !== 'mp4') {
            $errors[] = 'Поддерживаются только файлы с расширением .mp4.';
        }

        if ($mimeType !== '' && !in_array($mimeType, ['video/mp4', 'application/mp4', 'video/quicktime'], true)) {
            $errors[] = 'Файл не похож на MP4-видео. MIME type: ' . $mimeType;
        }
    }

    if ($categoryId <= 0 || !in_array($categoryId, $categoryIds, true)) {
        $errors[] = 'Выберите категорию видео.';
    }

    if ($errors === []) {
        $id = bin2hex(random_bytes(8));
        $safeTitle = $title !== '' ? $title : pathinfo((string) $file['name'], PATHINFO_FILENAME);
        $originalRelativePath = 'storage/originals/' . $id . '.mp4';
        $hlsRelativeDirectory = 'storage/hls/' . $id;
        $hlsRelativePlaylist = $hlsRelativeDirectory . '/index.m3u8';
        $originalAbsolutePath = public_path($originalRelativePath);

        if (!move_uploaded_file((string) $file['tmp_name'], $originalAbsolutePath)) {
            $errors[] = 'Не удалось сохранить оригинальный файл.';
        } else {
            $selectedCategory = null;
            foreach ($categories as $cat) {
                if ($cat->id === $categoryId) {
                    $selectedCategory = $cat;
                    break;
                }
            }

            if ($selectedCategory === null) {
                $errors[] = 'Выберите категорию видео.';
            } else {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $video = new Video(
                id: $id,
                categoryId: $categoryId,
                categoryName: $selectedCategory->name,
                categorySlug: $selectedCategory->slug,
                title: $safeTitle,
                originalFilename: (string) $file['name'],
                originalPath: $originalRelativePath,
                hlsPlaylistPath: $hlsRelativePlaylist,
                thumbnailPath: null,
                previewPath: null,
                status: VideoStatus::Queued,
                progressPercent: 0,
                ffmpegLog: '',
                queuedAt: $now,
                processingStartedAt: null,
                processedAt: null,
                createdAt: $now,
                updatedAt: $now,
            );

            $repository->create($video);

            try {
                app_publisher()->publishVideo($id);
                $watchUrl = 'watch.php?id=' . urlencode($id);
                if ($isAjaxUpload) {
                    header('Location: ' . $watchUrl);
                    upload_json_response(200, [
                        'ok' => true,
                        'video_id' => $id,
                        'watch_url' => $watchUrl,
                    ]);
                }

                redirect($watchUrl);
            } catch (Throwable $exception) {
                $errorMessage = 'Could not enqueue video job: ' . $exception->getMessage();
                $repository->update($id, [
                    'status' => VideoStatus::Failed,
                    'ffmpeg_log' => $errorMessage,
                    'processed_at' => gmdate(DATE_ATOM),
                ]);

                if ($isAjaxUpload) {
                    upload_json_response(500, [
                        'ok' => false,
                        'errors' => [$errorMessage],
                        'video_id' => $id,
                        'watch_url' => 'watch.php?id=' . urlencode($id),
                    ]);
                }

                redirect('watch.php?id=' . urlencode($id));
            }
            }
        }
    }

    if ($isAjaxUpload && $errors !== []) {
        upload_json_response(422, [
            'ok' => false,
            'errors' => $errors,
        ]);
    }
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Загрузка видео</title>
    <link rel="stylesheet" href="assets/styles.css">
</head>
<body>
<main class="container">
    <nav class="nav">
        <a href="index.php">Список видео</a>
    </nav>

    <section class="upload-layout">
        <div class="upload-showcase">
            <p class="eyebrow">Async video pipeline</p>
            <h1>Загрузить видео</h1>
            <p class="muted">MP4 попадёт в RabbitMQ, Python worker создаст HLS и thumbnail, а статус обработки будет обновляться автоматически.</p>

            <div class="pipeline-card">
                <div>
                    <span>1</span>
                    <strong>Upload</strong>
                    <p>Файл сохраняется на сервер</p>
                </div>
                <div>
                    <span>2</span>
                    <strong>Queue</strong>
                    <p>Job уходит в RabbitMQ</p>
                </div>
                <div>
                    <span>3</span>
                    <strong>Worker</strong>
                    <p>FFmpeg генерирует HLS и preview</p>
                </div>
            </div>
        </div>

        <div class="card upload-card">
            <div class="upload-card-header">
                <p class="eyebrow">Новый ролик</p>
                <h2>Добавить в ленту</h2>
                <p class="muted">Поддерживаются MP4-файлы до <?= e($maxUploadSizeLabel) ?>.</p>
            </div>

            <?php if ($errors !== []): ?>
                <div class="alert error">
                    <?php foreach ($errors as $error): ?>
                        <p><?= e($error) ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data" class="form upload-form" id="upload-form">
                <input type="hidden" name="MAX_FILE_SIZE" value="<?= e((string) $maxUploadBytes) ?>">

                <label>
                    Название
                    <input type="text" name="title" placeholder="Например: Demo video" value="<?= e($_POST['title'] ?? '') ?>">
                </label>

                <label>
                    Категория
                    <select name="category_id" required>
                        <option value="">Выберите категорию</option>
                        <?php foreach ($categories as $category): ?>
                            <?php $selected = (string) ($_POST['category_id'] ?? '') === (string) $category->id; ?>
                            <option value="<?= e((string) $category->id) ?>"<?= $selected ? ' selected' : '' ?>>
                                <?= e($category->name) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="file-drop">
                    <span class="file-drop-icon">MP4</span>
                    <strong id="file-drop-title">Выберите видео или перетащите файл</strong>
                    <span id="file-drop-name">Файл ещё не выбран</span>
                    <input type="file" name="video" accept="video/mp4,.mp4" required>
                </label>

                <button type="submit">Загрузить и поставить в очередь</button>
            </form>

            <div class="upload-progress" id="upload-progress" hidden>
                <div class="upload-progress-header">
                    <span id="upload-progress-label">Подготовка загрузки...</span>
                    <strong id="upload-progress-percent">0%</strong>
                </div>
                <progress id="upload-progress-bar" value="0" max="100"></progress>
                <p class="muted" id="upload-progress-details">Не закрывайте страницу до завершения загрузки файла.</p>
            </div>
        </div>
    </section>
</main>
<script>
    const maxUploadBytes = <?= (int) $maxUploadBytes ?>;
    const maxUploadSizeLabel = '<?= e($maxUploadSizeLabel) ?>';
    const form = document.getElementById('upload-form');
    const fileInput = form.querySelector('input[type="file"]');
    const fileDropName = document.getElementById('file-drop-name');
    const progressPanel = document.getElementById('upload-progress');
    const progressBar = document.getElementById('upload-progress-bar');
    const progressLabel = document.getElementById('upload-progress-label');
    const progressPercent = document.getElementById('upload-progress-percent');
    const progressDetails = document.getElementById('upload-progress-details');
    const submitButton = form.querySelector('button[type="submit"]');
    const formControls = form.querySelectorAll('input, select, button');

    function formatFileSize(bytes) {
        if (!Number.isFinite(bytes) || bytes <= 0) {
            return '';
        }

        const units = ['B', 'KB', 'MB', 'GB'];
        let size = bytes;
        let unitIndex = 0;

        while (size >= 1024 && unitIndex < units.length - 1) {
            size /= 1024;
            unitIndex += 1;
        }

        return `${size.toFixed(size >= 10 || unitIndex === 0 ? 0 : 1)} ${units[unitIndex]}`;
    }

    function setFormDisabled(disabled) {
        formControls.forEach((control) => {
            control.disabled = disabled;
        });
    }

    function showUploadError(message) {
        progressPanel.hidden = false;
        progressBar.value = 0;
        progressPercent.textContent = '';
        progressLabel.textContent = 'Ошибка загрузки.';
        progressDetails.textContent = message;
        setFormDisabled(false);
    }

    function validateSelectedFileSize(file) {
        if (!file || file.size <= maxUploadBytes) {
            return true;
        }

        showUploadError(`Файл ${formatFileSize(file.size)} превышает лимит ${maxUploadSizeLabel}. Выберите файл меньшего размера.`);
        return false;
    }

    fileInput.addEventListener('change', () => {
        if (fileInput.files.length === 0) {
            fileDropName.textContent = 'Файл ещё не выбран';
            return;
        }

        const file = fileInput.files[0];
        const size = formatFileSize(file.size);
        const label = size !== '' ? `${file.name} (${size})` : file.name;
        fileDropName.textContent = file.size > maxUploadBytes
            ? `${label} — превышает лимит ${maxUploadSizeLabel}`
            : label;
    });

    form.addEventListener('submit', (event) => {
        if (!window.XMLHttpRequest || !window.FormData) {
            return;
        }

        event.preventDefault();

        const file = fileInput.files[0] || null;
        if (!validateSelectedFileSize(file)) {
            return;
        }

        const formData = new FormData(form);
        const request = new XMLHttpRequest();

        progressPanel.hidden = false;
        setFormDisabled(true);
        progressBar.value = 0;
        progressPercent.textContent = '0%';
        progressLabel.textContent = 'Загрузка видео на сервер...';
        progressDetails.textContent = 'Не закрывайте страницу до завершения загрузки файла.';

        request.upload.addEventListener('progress', (progressEvent) => {
            if (!progressEvent.lengthComputable) {
                progressLabel.textContent = 'Загрузка видео на сервер...';
                progressPercent.textContent = '';
                return;
            }

            const percent = Math.round((progressEvent.loaded / progressEvent.total) * 100);
            progressBar.value = percent;
            progressPercent.textContent = `${percent}%`;
            if (percent >= 100) {
                progressLabel.textContent = 'Файл получен сервером, ставим задачу в очередь...';
                progressDetails.textContent = 'Сервер сохраняет файл и публикует задачу для worker-а.';
            }
        });

        let responseHandled = false;
        let redirectStarted = false;

        function parseUploadResponse() {
            try {
                return JSON.parse(request.responseText);
            } catch (error) {
                return null;
            }
        }

        function watchUrlFromResponse(data) {
            if (data && data.watch_url) {
                return data.watch_url;
            }

            if (data && data.video_id) {
                return `watch.php?id=${encodeURIComponent(data.video_id)}`;
            }

            return request.getResponseHeader('Location') || '';
        }

        function redirectToWatch(watchUrl) {
            if (redirectStarted || watchUrl === '') {
                return false;
            }

            redirectStarted = true;
            progressBar.value = 100;
            progressPercent.textContent = '100%';
            progressLabel.textContent = 'Файл загружен. Задача поставлена в очередь.';
            progressDetails.textContent = 'Переходим на страницу статуса обработки...';
            console.info('Upload completed. Received watch URL for processing status page:', watchUrl);
            window.location.href = watchUrl;
            window.setTimeout(() => {
                window.location.replace(watchUrl);
            }, 500);
            return true;
        }

        function handleUploadComplete() {
            if (responseHandled || request.readyState !== XMLHttpRequest.DONE) {
                return;
            }

            responseHandled = true;
            const data = parseUploadResponse();

            if (request.status >= 200 && request.status < 300 && data && data.ok && redirectToWatch(watchUrlFromResponse(data))) {
                return;
            }

            if (request.status >= 200 && request.status < 300 && redirectToWatch(watchUrlFromResponse(data))) {
                return;
            }

            const errors = data && Array.isArray(data.errors) ? data.errors : [];
            showUploadError(errors.length > 0
                ? errors.join(' ')
                : 'Сервер вернул ошибку. Попробуйте ещё раз или проверьте размер и формат файла.');
        }

        request.addEventListener('readystatechange', handleUploadComplete);
        request.addEventListener('load', handleUploadComplete);

        request.addEventListener('error', () => {
            showUploadError('Проверьте соединение и попробуйте ещё раз.');
        });

        request.addEventListener('loadend', () => {
            if (redirectStarted || request.status < 200 || request.status >= 300) {
                return;
            }

            handleUploadComplete();
        });

        request.open('POST', form.action || window.location.href);
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        request.setRequestHeader('Accept', 'application/json');
        request.send(formData);
    });
</script>
</body>
</html>
