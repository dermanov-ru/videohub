# PHP Video HLS Demo Guide

Этот гид описывает архитектуру demo-проекта: загрузка MP4, постановка задачи в RabbitMQ, фоновая HLS-конвертация через Python worker + FFmpeg и воспроизведение через HLS.js.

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
  -> data/videos.json: status=queued
  -> RabbitMQ queue: video_transcoding
  -> Python worker: status=processing
  -> FFmpeg HLS conversion
  -> public/storage/hls/{id}/index.m3u8
  -> public/storage/hls/{id}/segment_*.ts
  -> data/videos.json: status=ready or failed
  -> public/status.php polling
  -> public/watch.php
  -> HLS.js playback
```

Этот flow намеренно разделяет web-запрос и тяжёлую обработку. Пользователь не ждёт FFmpeg в HTTP-запросе: после upload он сразу попадает на страницу статуса, а конвертация выполняется отдельным worker-процессом.

## Компоненты

`public/index.php`

Показывает список видео из JSON-хранилища, статус обработки и ссылку на просмотр для готовых видео.

`public/upload.php`

Принимает MP4-файл, валидирует upload, сохраняет оригинал, создаёт запись `queued` и публикует job в RabbitMQ.

`public/status.php`

Возвращает JSON-статус видео для polling UI: `queued`, `processing`, `ready`, `failed`.

`public/watch.php`

Загружает метаданные видео и подключает HLS.js. Если браузер умеет native HLS, используется встроенное воспроизведение.

`src/VideoRepository.php`

Инкапсулирует работу с `data/videos.json`: чтение, поиск, создание и обновление записей. Запись выполняется через временный файл и `rename`, чтобы снизить риск повреждения JSON.

`src/VideoProcessor.php`

Оставлен как PHP-реализация FFmpeg-конвертации, но основной async pipeline использует Python worker.

`src/QueueConnection.php` и `src/QueuePublisher.php`

Инкапсулируют подключение к RabbitMQ и публикацию persistent messages в durable queue.

`src/helpers.php`

Содержит bootstrap, генерацию путей, HTML escaping, redirect и человекочитаемые статусы.

`worker/worker.py`

Долгоживущий Python consumer. Читает RabbitMQ jobs, обновляет `data/videos.json`, запускает FFmpeg через `subprocess`, сохраняет лог и ack-ает сообщение после обработки.

## Границы Ответственности

PHP web app отвечает за:

- приём и валидацию MP4 upload;
- сохранение оригинального файла;
- запись metadata в `data/videos.json`;
- публикацию job в RabbitMQ;
- отображение списка видео, страницы статуса и player-а.

RabbitMQ отвечает за:

- буферизацию задач конвертации;
- доставку job worker-у;
- durable queue и persistent messages для demo-надежности.

Python worker отвечает за:

- получение job из очереди;
- перевод статуса `queued -> processing`;
- запуск FFmpeg;
- запись HLS-файлов;
- перевод статуса `processing -> ready/failed`;
- сохранение FFmpeg log.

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
  "queued_at": "2026-05-06T09:00:00+00:00",
  "processing_started_at": "2026-05-06T09:00:02+00:00",
  "processed_at": "2026-05-06T09:00:10+00:00",
  "created_at": "2026-05-06T09:00:00+00:00",
  "updated_at": "2026-05-06T09:00:10+00:00"
}
```

Исходные видео сохраняются в `public/storage/originals/`.

HLS-артефакты сохраняются в `public/storage/hls/{id}/`.

## Очередь И Worker

RabbitMQ выбран вместо Kafka, потому что задача является background job processing: нужен consumer, ack и возможность retries. Kafka полезнее для event streaming и replayable logs, но для одиночной transcoding queue она избыточна.

Worker сделан на Python, потому что это отдельный фоновый процесс, которому не нужен PHP runtime. Python даёт простой RabbitMQ consumer через `pika` и понятный запуск FFmpeg через `subprocess`.

Статусы:

- `queued`: файл сохранён, job опубликован в RabbitMQ.
- `processing`: worker забрал job и запустил обработку.
- `ready`: HLS playlist и segments готовы.
- `failed`: публикация job или FFmpeg завершились ошибкой.

Очередь называется `video_transcoding`. PHP publisher отправляет сообщение вида:

```json
{
  "video_id": "safe-random-id"
}
```

Сообщение persistent, очередь durable. Worker использует `prefetch_count=1`, чтобы один worker не забирал несколько тяжёлых FFmpeg jobs одновременно.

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

PHP Docker-образ основан на `php:8.3-cli`, устанавливает Composer dependencies и запускает built-in web server.

Python worker-образ основан на `python:3.12-slim`, устанавливает FFmpeg и `pika`.

RabbitMQ запускается отдельным сервисом на `rabbitmq:3-management`.

`docker/php.ini` задаёт лимиты, подходящие для demo upload:

```ini
upload_max_filesize = 500M
post_max_size = 520M
max_execution_time = 0
memory_limit = 512M
```

Compose публикует приложение на `localhost:8080`, внутри контейнера PHP built-in server слушает `0.0.0.0:8000`. RabbitMQ Management UI доступен на `localhost:15672`.

Сервисы:

- `app`: PHP web app, порт `8080:8000`.
- `worker`: Python FFmpeg worker, без публичных портов.
- `rabbitmq`: RabbitMQ AMQP `5672` и Management UI `15672`.

`app` и `worker` запускаются от пользователя `1000:1000`, чтобы файлы в bind mount не становились root-owned в WSL.

## Проверка

Синтаксис PHP:

```bash
docker compose exec app php -l public/index.php
docker compose exec app php -l public/upload.php
docker compose exec app php -l public/status.php
docker compose exec app php -l public/watch.php
docker compose exec app php -l src/helpers.php
docker compose exec app php -l src/VideoRepository.php
docker compose exec app php -l src/VideoProcessor.php
docker compose exec app php -l src/QueueConnection.php
docker compose exec app php -l src/QueuePublisher.php
```

Проверка FFmpeg:

```bash
docker compose exec app ffmpeg -version
```

Проверка worker:

```bash
docker compose logs -f worker
```

Проверка HTTP:

```bash
curl -I http://localhost:8080/
```

Проверка RabbitMQ UI:

```bash
curl -I http://localhost:15672/
```

Проверка статуса конкретного видео:

```bash
curl http://localhost:8080/status.php?id=<video-id>
```

## Troubleshooting

`upload.php` возвращает страницу со статусом `failed` сразу после загрузки:

Проверьте доступность RabbitMQ и логи `app`. Скорее всего PHP publisher не смог подключиться к RabbitMQ или объявить очередь.

```bash
docker compose logs app
docker compose logs rabbitmq
```

Видео остаётся в `queued`:

Проверьте, что worker запущен и подключился к очереди.

```bash
docker compose ps
docker compose logs worker
```

Видео переходит в `failed`:

Откройте `FFmpeg log` в карточке видео. Обычно проблема в неподдерживаемом codec/container, повреждённом файле или ошибке записи в `public/storage/hls/`.

Файлы стали недоступны из WSL:

Восстановите владельца bind mount директорий:

```bash
docker compose run --rm --user root app chown -R 1000:1000 /app/data /app/public/storage
```

## Ограничения Demo-Версии

- JSON-хранилище подходит для demo, но не для конкурентной production-нагрузки.
- Нет dead-letter exchange и политики retry/backoff.
- Нет авторизации, CDN и object storage.
- Нет adaptive bitrate ladder, генерируется один HLS-вариант.

## Как Развивать До Production

- Хранить оригиналы и HLS в object storage.
- Добавить CDN перед HLS-артефактами.
- Перейти с JSON на БД для метаданных.
- Добавить статусы job, retries и idempotency.
- Добавить observability: метрики длительности конвертации, размер файлов, ошибки FFmpeg, latency playback.
- Генерировать несколько bitrate profiles и master playlist для adaptive streaming.
