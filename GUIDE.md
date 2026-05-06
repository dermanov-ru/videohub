# PHP Video HLS Demo Guide

Этот гид описывает архитектуру первой версии demo-проекта: загрузка MP4, HLS-конвертация через FFmpeg и воспроизведение через HLS.js.

## Быстрый Старт

```bash
docker compose up --build -d
```

После запуска приложение доступно по адресу:

```text
http://localhost:8080
```

Остановка:

```bash
docker compose down
```

## Основной Flow

```text
Browser upload
  -> public/upload.php
  -> public/storage/originals/{id}.mp4
  -> data/videos.json: status=processing
  -> FFmpeg HLS conversion
  -> public/storage/hls/{id}/index.m3u8
  -> public/storage/hls/{id}/segment_*.ts
  -> data/videos.json: status=ready or failed
  -> public/watch.php
  -> HLS.js playback
```

## Компоненты

`public/index.php`

Показывает список видео из JSON-хранилища, статус обработки и ссылку на просмотр для готовых видео.

`public/upload.php`

Принимает MP4-файл, валидирует upload, сохраняет оригинал и запускает синхронную HLS-конвертацию.

`public/watch.php`

Загружает метаданные видео и подключает HLS.js. Если браузер умеет native HLS, используется встроенное воспроизведение.

`src/VideoRepository.php`

Инкапсулирует работу с `data/videos.json`: чтение, поиск, создание и обновление записей. Запись выполняется через временный файл и `rename`, чтобы снизить риск повреждения JSON.

`src/VideoProcessor.php`

Формирует и запускает FFmpeg-команду, создаёт HLS playlist и `.ts` segments, возвращает статус и лог выполнения.

`src/helpers.php`

Содержит bootstrap, генерацию путей, HTML escaping, redirect и человекочитаемые статусы.

## Данные И Файлы

`data/videos.json` хранит метаданные:

```json
{
  "id": "safe-random-id",
  "title": "Demo video",
  "original_filename": "input.mp4",
  "original_path": "storage/originals/safe-random-id.mp4",
  "hls_playlist_path": "storage/hls/safe-random-id/index.m3u8",
  "status": "ready",
  "ffmpeg_log": "...",
  "created_at": "2026-05-06T09:00:00+00:00",
  "updated_at": "2026-05-06T09:00:10+00:00"
}
```

Исходные видео сохраняются в `public/storage/originals/`.

HLS-артефакты сохраняются в `public/storage/hls/{id}/`.

## FFmpeg

Проект использует команду такого типа:

```bash
ffmpeg -y -i input.mp4 \
  -codec:v libx264 \
  -codec:a aac \
  -hls_time 10 \
  -hls_playlist_type vod \
  -hls_segment_filename "segment_%03d.ts" \
  index.m3u8
```

Все stdout/stderr FFmpeg сохраняются в `ffmpeg_log`, чтобы ошибки были доступны в UI.

## Docker

Docker-образ основан на `php:8.3-cli` и устанавливает FFmpeg через apt.

`docker/php.ini` задаёт лимиты, подходящие для demo upload:

```ini
upload_max_filesize = 500M
post_max_size = 520M
max_execution_time = 0
memory_limit = 512M
```

Compose публикует приложение на `localhost:8080`, внутри контейнера PHP built-in server слушает `0.0.0.0:8000`.

## Проверка

Синтаксис PHP:

```bash
docker compose exec app php -l public/index.php
docker compose exec app php -l public/upload.php
docker compose exec app php -l public/watch.php
docker compose exec app php -l src/helpers.php
docker compose exec app php -l src/VideoRepository.php
docker compose exec app php -l src/VideoProcessor.php
```

Проверка FFmpeg:

```bash
docker compose exec app ffmpeg -version
```

Проверка HTTP:

```bash
curl -I http://localhost:8080/
```

## Ограничения Demo-Версии

- Конвертация выполняется синхронно во время upload-запроса.
- JSON-хранилище подходит для demo, но не для конкурентной production-нагрузки.
- Нет авторизации, CDN, object storage, очередей и worker-процессов.
- Нет adaptive bitrate ladder, генерируется один HLS-вариант.

## Как Развивать До Production

- Вынести FFmpeg в queue/worker.
- Хранить оригиналы и HLS в object storage.
- Добавить CDN перед HLS-артефактами.
- Перейти с JSON на БД для метаданных.
- Добавить статусы job, retries и idempotency.
- Добавить observability: метрики длительности конвертации, размер файлов, ошибки FFmpeg, latency playback.
- Генерировать несколько bitrate profiles и master playlist для adaptive streaming.
