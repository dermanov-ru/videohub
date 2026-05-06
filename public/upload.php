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
$uploadServicePublicUrl = app_config()->uploadServicePublicUrl;
$videoAccept = VideoContainerRules::htmlAcceptAttribute();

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
    $resolvedExt = null;

    if (!is_array($file)) {
        $errors[] = 'Выберите видеофайл для загрузки.';
    } elseif (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errors[] = UploadError::fromCode((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE))->message();
    } elseif (!is_uploaded_file((string) $file['tmp_name'])) {
        $errors[] = 'Файл не прошёл проверку загрузки.';
    } elseif ((int) $file['size'] > $maxUploadBytes) {
        $errors[] = 'Файл превышает лимит ' . $maxUploadSizeLabel . '.';
    } else {
        $originalName = (string) $file['name'];
        $resolvedExt = VideoContainerRules::normalizeExtensionFromFilename($originalName);
        if ($resolvedExt === null) {
            $errors[] = 'Поддерживаются только популярные видеоформаты (MP4, MOV, WebM, MKV и др.).';
        } else {
            $mimeErr = VideoContainerRules::validateFileOnDisk((string) $file['tmp_name'], $resolvedExt);
            if ($mimeErr !== null) {
                $errors[] = $mimeErr;
            }
        }
    }

    if ($categoryId <= 0 || !in_array($categoryId, $categoryIds, true)) {
        $errors[] = 'Выберите категорию видео.';
    }

    if ($errors === [] && $resolvedExt !== null && is_array($file)) {
        $id = bin2hex(random_bytes(8));
        $safeTitle = $title !== '' ? $title : pathinfo((string) $file['name'], PATHINFO_FILENAME);
        $originalRelativePath = 'storage/originals/' . $id . '.' . $resolvedExt;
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
                $storedSize = filesize($originalAbsolutePath);
                $originalSizeBytes = ($storedSize !== false && $storedSize > 0)
                    ? (int) $storedSize
                    : (int) ($file['size'] ?? 0);
                if ($originalSizeBytes <= 0) {
                    $originalSizeBytes = null;
                }
                $video = new Video(
                    id: $id,
                    categoryId: $categoryId,
                    categoryName: $selectedCategory->name,
                    categorySlug: $selectedCategory->slug,
                    title: $safeTitle,
                    originalFilename: (string) $file['name'],
                    originalPath: $originalRelativePath,
                    originalSizeBytes: $originalSizeBytes,
                    hlsPlaylistPath: $hlsRelativePlaylist,
                    thumbnailPath: null,
                    previewPath: null,
                    status: VideoStatus::Queued,
                    progressPercent: 0,
                    hlsSegmentCount: null,
                    durationSeconds: null,
                    ffmpegLog: '',
                    queuedAt: $now,
                    processingStartedAt: null,
                    processedAt: null,
                    createdAt: $now,
                    updatedAt: $now,
                    viewsCount: 0,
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
            <p class="muted">Видео попадёт в RabbitMQ, Python worker создаст HLS и thumbnail, а статус обработки будет обновляться автоматически.</p>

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
                <p class="muted">Поддерживаются популярные видеоформаты до <?= e($maxUploadSizeLabel) ?>.</p>
                <?php if ($uploadServicePublicUrl === null): ?>
                    <p class="muted">Чанковая загрузка через отдельный сервис отключена (не задан <code>UPLOAD_SERVICE_PUBLIC_URL</code> для приложения). Используется загрузка через PHP; для очень больших файлов задайте URL сервиса в окружении.</p>
                <?php endif; ?>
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
                    <span class="file-drop-icon">Видео</span>
                    <strong id="file-drop-title">Выберите видео или перетащите файл</strong>
                    <span id="file-drop-name">Файл ещё не выбран</span>
                    <input type="file" name="video" accept="<?= e($videoAccept) ?>" required>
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
    const uploadServiceBase = <?= json_encode($uploadServicePublicUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const form = document.getElementById('upload-form');
    const fileInput = form.querySelector('input[type="file"]');
    const fileDropName = document.getElementById('file-drop-name');
    const progressPanel = document.getElementById('upload-progress');
    const progressBar = document.getElementById('upload-progress-bar');
    const progressLabel = document.getElementById('upload-progress-label');
    const progressPercent = document.getElementById('upload-progress-percent');
    const progressDetails = document.getElementById('upload-progress-details');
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

    function setProgressUpload(percent, label, details) {
        progressBar.value = percent;
        progressPercent.textContent = `${percent}%`;
        progressLabel.textContent = label;
        progressDetails.textContent = details;
    }

    async function readErrorMessage(response) {
        const text = await response.text();
        try {
            const data = JSON.parse(text);
            if (data && Array.isArray(data.errors) && data.errors.length > 0) {
                return data.errors.join(' ');
            }
            if (data && data.error) {
                return data.error;
            }
        } catch (e) {
            /* ignore */
        }
        return text || `HTTP ${response.status}`;
    }

    function redirectToWatch(watchUrl) {
        if (!watchUrl) {
            return;
        }
        progressBar.value = 100;
        progressPercent.textContent = '100%';
        progressLabel.textContent = 'Файл загружен. Задача поставлена в очередь.';
        progressDetails.textContent = 'Переходим на страницу статуса обработки...';
        window.location.href = watchUrl;
        window.setTimeout(() => {
            window.location.replace(watchUrl);
        }, 500);
    }

    async function submitViaChunkUpload(file) {
        const base = String(uploadServiceBase).replace(/\/$/, '');
        progressPanel.hidden = false;
        setFormDisabled(true);
        setProgressUpload(0, 'Создаём сессию загрузки...', 'Подключение к сервису загрузки...');

        const createRes = await fetch(`${base}/v1/uploads`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ filename: file.name, total_size: file.size }),
        });
        if (!createRes.ok) {
            showUploadError(await readErrorMessage(createRes));
            return;
        }
        const createData = await createRes.json();
        const uploadId = createData.upload_id;
        const extension = createData.extension || '';
        const hint = Number(createData.chunk_size_hint) > 0 ? Number(createData.chunk_size_hint) : 8 * 1024 * 1024;
        const total = file.size;
        let offset = 0;

        while (offset < total) {
            const end = Math.min(offset + hint, total) - 1;
            const chunk = file.slice(offset, end + 1);
            const range = `bytes ${offset}-${end}/${total}`;
            const putRes = await fetch(`${base}/v1/uploads/${encodeURIComponent(uploadId)}/chunk`, {
                method: 'PUT',
                headers: { 'Content-Range': range },
                body: chunk,
            });
            if (!putRes.ok) {
                showUploadError(await readErrorMessage(putRes));
                return;
            }
            offset = end + 1;
            const pct = total > 0 ? Math.round((offset / total) * 90) : 0;
            setProgressUpload(pct, 'Загрузка видео на сервер...', `Отправлено ${formatFileSize(offset)} из ${formatFileSize(total)}`);
        }

        setProgressUpload(92, 'Завершение загрузки файла...', 'Проверка целостности на сервере...');
        const completeRes = await fetch(`${base}/v1/uploads/${encodeURIComponent(uploadId)}/complete`, { method: 'POST' });
        if (!completeRes.ok) {
            showUploadError(await readErrorMessage(completeRes));
            return;
        }

        const titleInput = form.querySelector('input[name="title"]');
        const categorySelect = form.querySelector('select[name="category_id"]');
        const registerBody = {
            upload_id: uploadId,
            title: titleInput ? titleInput.value : '',
            category_id: categorySelect ? Number(categorySelect.value) : 0,
            original_filename: file.name,
            original_extension: extension,
        };

        setProgressUpload(96, 'Регистрация видео...', 'Сохранение в каталог и постановка в очередь...');
        const regRes = await fetch('upload_register.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'application/json',
            },
            body: JSON.stringify(registerBody),
        });
        const regText = await regRes.text();
        let regData = null;
        try {
            regData = JSON.parse(regText);
        } catch (e) {
            regData = null;
        }
        if (!regRes.ok || !regData || !regData.ok) {
            const msg = regData && Array.isArray(regData.errors) && regData.errors.length > 0
                ? regData.errors.join(' ')
                : regText || 'Ошибка регистрации видео.';
            showUploadError(msg);
            return;
        }
        redirectToWatch(regData.watch_url || '');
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

        if (uploadServiceBase) {
            submitViaChunkUpload(file).catch(() => {
                showUploadError('Проверьте соединение и попробуйте ещё раз.');
            });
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

        function redirectMultipart(watchUrl) {
            if (redirectStarted || watchUrl === '') {
                return false;
            }

            redirectStarted = true;
            progressBar.value = 100;
            progressPercent.textContent = '100%';
            progressLabel.textContent = 'Файл загружен. Задача поставлена в очередь.';
            progressDetails.textContent = 'Переходим на страницу статуса обработки...';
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

            if (request.status >= 200 && request.status < 300 && data && data.ok && redirectMultipart(watchUrlFromResponse(data))) {
                return;
            }

            if (request.status >= 200 && request.status < 300 && redirectMultipart(watchUrlFromResponse(data))) {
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
