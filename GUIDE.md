# PHP Video HLS Demo Guide

Этот гид описывает архитектуру demo-проекта: загрузка MP4, постановка задачи в RabbitMQ, фоновая HLS-конвертация через Python worker + FFmpeg, генерация коротких hover-preview и воспроизведение через HLS.js.

## Быстрый Старт

```bash
docker compose up --build -d
docker compose exec app php bin/migrate.php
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
  -> MySQL videos: status=queued
  -> RabbitMQ queue: video_transcoding
  -> Python worker: status=processing
  -> FFmpeg HLS conversion
  -> public/storage/hls/{id}/index.m3u8
  -> public/storage/hls/{id}/segment_*.ts
  -> FFmpeg preview generation
  -> public/storage/previews/{id}.mp4
  -> MySQL videos: status=ready or failed
  -> public/index.php hover preview
  -> public/status.php polling
  -> public/watch.php
  -> HLS.js playback
  -> public/view.php: unique view on first Play
```

Этот flow намеренно разделяет web-запрос и тяжёлую обработку. Пользователь не ждёт FFmpeg в HTTP-запросе: после upload он сразу попадает на страницу статуса, а конвертация выполняется отдельным worker-процессом.

## Компоненты

`public/index.php`

Показывает список видео из MySQL, боковое меню категорий с количеством роликов, статус обработки и ссылку на просмотр для готовых видео. Для готовых роликов с `preview_path` рендерит muted `<video>` и запускает короткий preview при hover/focus на карточке.

`public/category.php`

Рендерит страницу категории по `slug`, выводит название категории в `h1` и фильтрует ленту по `videos.category_id`.

`public/router.php`

Маршрутизирует ЧПУ-ссылки `/category/{slug}` на `public/category.php` при запуске через PHP built-in server.

`public/upload.php`

Принимает MP4-файл и выбранную категорию, валидирует upload, сохраняет оригинал, создаёт запись `queued` и публикует job в RabbitMQ.

`public/status.php`

Возвращает JSON-статус видео для polling UI: `queued`, `processing`, `ready`, `failed`.

`public/watch.php`

Загружает метаданные видео, показывает количество просмотров и подключает HLS.js. Если браузер умеет native HLS, используется встроенное воспроизведение.

`public/view.php`

Принимает первое Play-событие с frontend, пишет уникальный просмотр в MySQL и возвращает актуальный счётчик.

`src/Database.php`

Создаёт PDO-подключение к MySQL на основе `MYSQL_*` переменных окружения.

`src/VideoRepository.php`

Инкапсулирует работу с MySQL: чтение, поиск, создание и обновление видео, выборку категорий с количеством роликов, фильтр по категории, а также запись и подсчёт просмотров.

`src/VideoProcessor.php`

Оставлен как PHP-реализация FFmpeg-конвертации, но основной async pipeline использует Python worker.

`src/QueueConnection.php` и `src/QueuePublisher.php`

Инкапсулируют подключение к RabbitMQ и публикацию persistent messages в durable queue.

`src/helpers.php`

Содержит bootstrap, генерацию путей, HTML escaping, redirect и человекочитаемые статусы.

`worker/worker.py`

Долгоживущий Python consumer. Читает RabbitMQ jobs, обновляет MySQL, запускает FFmpeg через `subprocess`, сохраняет HLS/thumbnail/preview, пишет лог и ack-ает сообщение после обработки.

## Границы Ответственности

PHP web app отвечает за:

- приём и валидацию MP4 upload;
- сохранение оригинального файла;
- запись metadata в MySQL;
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
- генерацию thumbnail и silent preview для главной ленты;
- обновление общего прогресса с учётом HLS и preview-стадии;
- перевод статуса `processing -> ready/failed`;
- сохранение FFmpeg log.

## Данные И Файлы

MySQL table `videos` хранит метаданные:

```json
{
  "id": "safe-random-id",
  "category_id": 1,
  "category_name": "Музыка",
  "category_slug": "music",
  "title": "Demo video",
  "original_filename": "input.mp4",
  "original_path": "storage/originals/safe-random-id.mp4",
  "hls_playlist_path": "storage/hls/safe-random-id/index.m3u8",
  "thumbnail_path": "storage/thumbnails/safe-random-id.jpg",
  "preview_path": "storage/previews/safe-random-id.mp4",
  "status": "ready",
  "progress_percent": 100,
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

Thumbnail сохраняется в `public/storage/thumbnails/{id}.jpg`.

Hover-preview сохраняется в `public/storage/previews/{id}.mp4`. Это отдельный MP4-файл без аудио для главной страницы: если исходник длиннее 30 секунд, worker берёт до 10 равномерно распределённых фрагментов по 3 секунды; если исходник короче, preview создаётся из всего доступного видео.

MySQL table `views` хранит уникальные просмотры по `(video_id, viewer_key)`. Frontend хранит `viewer_key` и отметку просмотра в `localStorage`, но окончательная защита от повторного инкремента находится на backend через уникальный индекс.

MySQL table `categories` хранит справочник разделов: `id`, `name`, `slug`, `created_at`, `updated_at`. Миграция создаёт базовые категории `Разное`, `Музыка`, `Спорт`, `Обучение`, `Путешествия`; старые видео получают категорию `Разное`.

## Миграции

Миграции лежат в `database/migrations/` и запускаются через PHP runner:

```bash
docker compose exec app php bin/migrate.php
```

Runner создаёт служебную таблицу `schema_migrations`, пропускает уже применённые файлы и безопасно импортирует старые записи из `data/videos.json` в MySQL через `INSERT IGNORE`. Это нужно для плавного перехода от JSON-хранилища к таблице `videos` без потери уже загруженных роликов.

Миграции создают:

- `videos`: основную таблицу метаданных роликов.
- `views`: таблицу уникальных просмотров.
- `categories`: справочник категорий с ЧПУ `slug`.
- `schema_migrations`: список применённых миграций.

Повторный запуск миграций является штатной операцией после `docker compose up --build -d`.

## Индексы и запросы ленты

Главная страница ([`VideoRepository::all`](src/VideoRepository.php)) выбирает видео с join на категории и сортирует по `ORDER BY v.created_at DESC`. Для этого в базовой миграции уже есть индекс `idx_videos_created_at (created_at)`.

Страница категории фильтрует по `c.slug` (фактически по `videos.category_id`) и использует тот же порядок по `created_at`. Составной индекс `idx_videos_category_created (category_id, created_at)` (миграция `006_*.sql`) уменьшает вероятность `filesort` на больших таблицах по сравнению с отдельным индексом только на `category_id`. Это типичный приём для лент в проде; в демо объём данных маленький, но схема остаётся честной.

## Наблюдаемость

- **`X-Request-ID`**: при подключении [`src/helpers.php`](src/helpers.php) вызывается [`init_request_context()`](src/RequestContext.php) — если заголовок передан и не длиннее 128 символов, он попадает в логи как `request_id`, иначе генерируется случайный id.
- **`log_app()`**: пишет в PHP `error_log` одну JSON-строку на событие (`ts`, `level`, `message`, `request_id`, дополнительные поля). Используется точечно, например при ошибке публикации в RabbitMQ ([`QueuePublisher`](src/QueuePublisher.php)).
- **`public/health.php`**: лёгкий readiness для оркестраторов — `SELECT 1` к MySQL; ответ JSON с полем `request_id`. RabbitMQ в health не проверяется (можно расширить отдельно, чтобы не помечать приложение «нездоровым» при кратковременной недоступности брокера).

## Учёт Просмотров

Детальная страница показывает счётчик просмотров из MySQL. Когда пользователь нажимает Play, JavaScript в `public/watch.php`:

1. Проверяет `localStorage`, не был ли этот ролик уже просмотрен в текущем браузере.
2. Берёт существующий `viewer_key` или создаёт новый.
3. Отправляет `POST` на `public/view.php`.
4. Сохраняет отметку `videoDemo:viewed:{videoId}` и обновляет счётчик из ответа API.

`public/view.php` делает `INSERT IGNORE` в `views`. Даже если пользователь вручную повторит запрос, уникальный индекс `(video_id, viewer_key)` не даст накрутить счётчик одним и тем же viewer key.

## Очередь И Worker

RabbitMQ выбран вместо Kafka, потому что задача является background job processing: нужен consumer, ack и возможность retries. Kafka полезнее для event streaming и replayable logs, но для одиночной transcoding queue она избыточна.

Worker сделан на Python, потому что это отдельный фоновый процесс, которому не нужен PHP runtime. Python даёт простой RabbitMQ consumer через `pika` и понятный запуск FFmpeg через `subprocess`.

Статусы:

- `queued`: файл сохранён, job опубликован в RabbitMQ.
- `processing`: worker забрал job и выполняет HLS-конвертацию, thumbnail и hover-preview.
- `ready`: HLS playlist, segments и вспомогательные файлы готовы.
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

После основной HLS-конвертации worker запускает отдельную preview-стадию. Общий `progress_percent` распределён так, чтобы пользователь видел продолжение работы после HLS: основная конвертация продвигает прогресс примерно до 90%, генерация preview доводит его до 99%, а 100% выставляется только в конце job. Если preview не удалось создать, видео всё равно может перейти в `ready`, потому что основной HLS-плеер уже готов; причина останется в `ffmpeg_log`.

Preview создаётся без аудио (`-an`) и с `-movflags +faststart`, чтобы браузер мог быстро начать muted playback в ленте.

## Docker

PHP Docker-образ основан на `php:8.5-cli`, устанавливает Composer dependencies и запускает built-in web server.

Python worker-образ основан на `python:3.12-slim`, устанавливает FFmpeg, `pika` и MySQL connector.

RabbitMQ запускается отдельным сервисом на `rabbitmq:3-management`.

MySQL запускается отдельным сервисом на `mysql:8.4`.

`docker/php.ini` задаёт лимиты, подходящие для demo upload:

```ini
upload_max_filesize = 1024M
post_max_size = 1100M
max_execution_time = 0
memory_limit = 1024M
```

Compose публикует приложение на `localhost:8080`, внутри контейнера PHP built-in server слушает `0.0.0.0:8000`. RabbitMQ Management UI доступен на `localhost:15672`, MySQL доступен внутри Compose как `mysql:3306`.

Сервисы:

- `app`: PHP web app, порт `8080:8000`.
- `worker`: Python FFmpeg worker, без публичных портов.
- `rabbitmq`: RabbitMQ AMQP `5672` и Management UI `15672`.
- `mysql`: база `video_hls_demo`, внутренний порт `3306`.

`app` и `worker` запускаются от пользователя `1000:1000`, чтобы файлы в bind mount не становились root-owned в WSL.

## Проверка

Синтаксис PHP:

```bash
docker compose exec app php -l public/index.php
docker compose exec app php -l public/upload.php
docker compose exec app php -l public/status.php
docker compose exec app php -l public/view.php
docker compose exec app php -l public/watch.php
docker compose exec app php -l src/Database.php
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

## Прод

С ноября 2026 videohub живёт на отдельной VM домашнего Proxmox (`10.10.40.10`, своя изолированная сеть). TLS, домен и проверка входа — на Caddy (edge).

- **Вход и запись.** Смотреть может любой. Загрузка (`/uploader/*`, `/upload_register.php`, `/api/upload`) — только после входа через Telegram-бота `api.dermanov.ru`, не больше 5 загрузок в сутки на человека. Админка (`/api/admin/*`) — только владелец. Проверяет edge: `forward_auth` в `api.dermanov.ru/v1/auth/check`; фронт шлёт токен заголовком `Authorization: Bearer …` (`frontend/src/lib/auth.ts`).
- **Загрузчик** открыт под тем же доменом: `https://videohub.dermanov.ru/uploader/` (`UPLOAD_SERVICE_PUBLIC_URL`).
- **Лимиты.** Файл до 3 ГБ. Загрузчик отказывает (507), если свободного места меньше 2× размера файла + 2 ГБ (`UPLOAD_MIN_FREE_BYTES`). Контейнеры с лимитами CPU и памяти (`docker-compose.prod.yml`), воркер с ffmpeg — 2 CPU и 2 ГБ.
- **Код в образах**, с хоста монтируются только данные (`$VIDEOHUB_DATA`: `storage`, `mysql`, `rabbitmq`, `.env`). Наружу опубликованы только 8104 и 8105 на адресе VM, туда пускает только edge.
- **Выкладка.** Push в `master` запускает `.github/workflows/deploy.yml` на self-hosted runner VM (метка `videohub-deploy`): `deploy/release.sh` собирает образы с тегом коммита, гоняет юнит-тесты, поднимает, мигрирует, проверяет `/health.php`, `/api/config`, `/healthz` и при провале возвращает прошлый тег. Из форков ничего не запускается: в workflow нет триггеров `pull_request`, в настройках репозитория включено подтверждение запусков от внешних участников.
- **Откат руками:** `sudo -u deploy /srv/videohub-deploy/release.sh --rollback [<тег>]` на VM.

## Как Развивать До Production

- Хранить оригиналы и HLS в object storage.
- Добавить CDN перед HLS-артефактами.
- Перейти с JSON на БД для метаданных.
- Добавить статусы job, retries и idempotency.
- Добавить observability: метрики длительности конвертации, размер файлов, ошибки FFmpeg, latency playback.
- Генерировать несколько bitrate profiles и master playlist для adaptive streaming.
