<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

ensure_app_directories();

$repository = app_repository();
$errors = [];
$maxUploadBytes = 500 * 1024 * 1024;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $file = $_FILES['video'] ?? null;
    $title = trim((string) ($_POST['title'] ?? ''));

    if (!is_array($file)) {
        $errors[] = 'Выберите MP4-файл для загрузки.';
    } elseif (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errors[] = upload_error_message((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE));
    } elseif (!is_uploaded_file((string) $file['tmp_name'])) {
        $errors[] = 'Файл не прошёл проверку загрузки.';
    } elseif ((int) $file['size'] > $maxUploadBytes) {
        $errors[] = 'Файл превышает лимит 500 MB.';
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
            $now = gmdate(DATE_ATOM);
            $video = [
                'id' => $id,
                'title' => $safeTitle,
                'original_filename' => (string) $file['name'],
                'original_path' => $originalRelativePath,
                'hls_playlist_path' => $hlsRelativePlaylist,
                'thumbnail_path' => null,
                'preview_path' => null,
                'status' => 'queued',
                'progress_percent' => 0,
                'ffmpeg_log' => '',
                'queued_at' => $now,
                'processing_started_at' => null,
                'processed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $repository->create($video);

            try {
                (new QueuePublisher())->publishVideo($id);
                redirect('watch.php?id=' . urlencode($id));
            } catch (Throwable $exception) {
                $repository->update($id, [
                    'status' => 'failed',
                    'ffmpeg_log' => 'Could not enqueue video job: ' . $exception->getMessage(),
                    'processed_at' => gmdate(DATE_ATOM),
                ]);
                redirect('watch.php?id=' . urlencode($id));
            }
        }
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
                <p class="muted">Поддерживаются MP4-файлы до 500 MB.</p>
            </div>

            <?php if ($errors !== []): ?>
                <div class="alert error">
                    <?php foreach ($errors as $error): ?>
                        <p><?= e($error) ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data" class="form upload-form" id="upload-form">
                <label>
                    Название
                    <input type="text" name="title" placeholder="Например: Demo video" value="<?= e($_POST['title'] ?? '') ?>">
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
    const form = document.getElementById('upload-form');
    const fileInput = form.querySelector('input[type="file"]');
    const fileDropName = document.getElementById('file-drop-name');
    const progressPanel = document.getElementById('upload-progress');
    const progressBar = document.getElementById('upload-progress-bar');
    const progressLabel = document.getElementById('upload-progress-label');
    const progressPercent = document.getElementById('upload-progress-percent');
    const progressDetails = document.getElementById('upload-progress-details');
    const submitButton = form.querySelector('button[type="submit"]');

    fileInput.addEventListener('change', () => {
        fileDropName.textContent = fileInput.files.length > 0 ? fileInput.files[0].name : 'Файл ещё не выбран';
    });

    form.addEventListener('submit', (event) => {
        if (!window.XMLHttpRequest || !window.FormData) {
            return;
        }

        event.preventDefault();

        const formData = new FormData(form);
        const request = new XMLHttpRequest();

        progressPanel.hidden = false;
        submitButton.disabled = true;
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
        });

        request.addEventListener('load', () => {
            if (request.status >= 200 && request.status < 400) {
                progressBar.value = 100;
                progressPercent.textContent = '100%';
                progressLabel.textContent = 'Файл загружен. Задача поставлена в очередь.';
                progressDetails.textContent = 'Переходим на страницу статуса обработки...';

                const redirectUrl = request.responseURL || 'index.php';
                window.location.href = redirectUrl;
                return;
            }

            progressLabel.textContent = 'Ошибка загрузки.';
            progressDetails.textContent = 'Сервер вернул ошибку. Попробуйте ещё раз или проверьте размер и формат файла.';
            submitButton.disabled = false;
        });

        request.addEventListener('error', () => {
            progressLabel.textContent = 'Ошибка сети при загрузке.';
            progressDetails.textContent = 'Проверьте соединение и попробуйте ещё раз.';
            submitButton.disabled = false;
        });

        request.open('POST', form.action || window.location.href);
        request.send(formData);
    });
</script>
</body>
</html>
