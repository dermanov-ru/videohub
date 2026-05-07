# PHP Video HLS Demo

Минимальный учебный проект: загрузка видео (популярные контейнеры: MP4, MOV, WebM, MKV и др.), постановка задачи в RabbitMQ, фоновая конвертация в HLS через Python worker + FFmpeg, генерация коротких preview для ленты и воспроизведение через HLS.js.

Подробное описание архитектуры и flow находится в [GUIDE.md](GUIDE.md).

## Требования

- Docker Compose

Docker Compose — основной способ запуска: **пять** сервисов — PHP web app, **upload-service (Go)**, MySQL, RabbitMQ и Python worker.

Для ручного запуска без Docker понадобятся:

- PHP 8.5+
- FFmpeg в `PATH`
- MySQL
- RabbitMQ
- Composer dependencies из `composer.json`
- Python 3.12+ и зависимости из `worker/requirements.txt`
- Для сборки upload-service: Go 1.22+ (или только Docker для образа)
- Браузер с поддержкой HLS.js

## Запуск

Через Docker Compose (из корня репозитория):

```bash
docker compose up --build -d
docker compose exec app php bin/migrate.php
```

Откройте http://localhost:8080.

RabbitMQ Management UI: http://localhost:15672.

**Сервис загрузки (Go)** слушает внутри сети Compose порт **8090**, на хост проброшен **8095** (`8095:8090`). Проверка:

```bash
curl -sS http://localhost:8095/healthz
```

Проверка PHP-приложения и MySQL (readiness, JSON):

```bash
curl -sS http://localhost:8080/health.php
```

MySQL внутри Compose: `mysql:3306`. База по умолчанию: `video_hls_demo`.

Лог web-приложения:

```bash
docker compose logs -f app
```

Лог upload-service:

```bash
docker compose logs -f upload-service
```

Лог worker-а:

```bash
docker compose logs -f worker
```

Остановка:

```bash
docker compose down
```

### Очистка БД и файлов (dev)

Скрипт `bin/clean.sh` умеет полностью пересоздать базу MySQL и/или очистить файлы в `public/storage/*`:

```bash
bin/clean.sh --all
```

Если нужно без интерактивного подтверждения:

```bash
bin/clean.sh --all --yes
```

Пересборка после изменения Dockerfile или зависимостей:

```bash
docker compose up --build -d
docker compose exec app php bin/migrate.php
```

### Переменные окружения (загрузка)

| Переменная | Где | Назначение |
|------------|-----|------------|
| `UPLOAD_SERVICE_PUBLIC_URL` | **app** | Базовый URL upload-service **как его видит браузер** (без завершающего `/`). Пример dev: `http://localhost:8095`. Если не задан, страница `upload.php` использует только multipart в PHP (ограничения `post_max_size` остаются). |
| `UPLOAD_CORS_ALLOW_ORIGIN` | **upload-service** | Значение заголовка `Access-Control-Allow-Origin` для запросов с сайта. Должен **точно совпадать** с origin страницы приложения (схема + хост + порт). Пример dev: `http://localhost:8080`. |
| `UPLOAD_MAX_BYTES` | **upload-service** | Максимальный размер одной загрузки (байты). Согласуйте с `UploadLimits::MAX_BYTES` в PHP (по умолчанию 1 ГиБ: `1073741824`). |
| `UPLOAD_ORIGINALS_DIR` | **upload-service** | Каталог оригиналов внутри контейнера (в Compose: `/app/public/storage/originals`, общий том с `app` и `worker`). |

### Переменные окружения (CDN для медиа)

CDN применяется **только** к `storage/hls/*` (playlist+segments), `storage/thumbnails/*` (постер) и `storage/previews/*` (hover-preview). Оригиналы (`storage/originals/*`) остаются на домене приложения.

- `CDN_ENABLED` (в **app**): `1` чтобы включить CDN, `0` чтобы выключить.
- `CDN_PUBLIC_URL` (в **app**): публичный base URL CDN без завершающего `/`. Пример: `https://videohub-cdn.dermanov.ru`

Пример для Docker Compose:

```bash
CDN_ENABLED=1
CDN_PUBLIC_URL=https://videohub-cdn.dermanov.ru
```

В **docker-compose.prod.yml** заданы примеры для боевого хоста (`UPLOAD_SERVICE_PUBLIC_URL` / `UPLOAD_CORS_ALLOW_ORIGIN` под ваш домен и порты). При смене домена или HTTPS обновите оба значения.

Локально без Docker:

```bash
php -S localhost:8000 -t public public/router.php
```

Загрузите видеофайл поддерживаемого формата. При настроенном URL сервиса загрузки браузер отправит файл чанками в Go, затем зарегистрирует ролик в PHP; иначе файл уйдёт multipart в PHP. После успеха откроется страница статуса; после обработки worker-ом появится плеер и hover-preview на главной.

## Сервисы

- `app`: PHP web-приложение (каталоги, MySQL, публикация в RabbitMQ, страницы и API регистрации после чанковой загрузки).
- `upload-service`: **Go** — приём файла чанками (`POST /v1/uploads`, `PUT …/chunk` с `Content-Range`, `POST …/complete`), сохранение в `public/storage/originals/{id}.{ext}`.
- `worker`: Python consumer, очередь `video_transcoding`, FFmpeg, HLS / thumbnail / preview, обновление MySQL.
- `rabbitmq`: брокер и Management UI.
- `mysql`: метаданные видео и уникальные просмотры.

## Миграции и данные

Схема MySQL создаётся SQL-миграциями из `database/migrations/`. Runner `bin/migrate.php` ведёт таблицу `schema_migrations`, поэтому команду можно запускать повторно:

```bash
docker compose exec app php bin/migrate.php
```

При первом запуске runner также импортирует существующие записи из legacy-файла `data/videos.json` через `INSERT IGNORE`, чтобы старые загруженные ролики не пропали после перехода на MySQL.

Основные таблицы:

- `categories`: справочник категорий с человекочитаемым `slug` для URL вида `/category/{slug}`.
- `videos`: метаданные роликов, связь с категорией, пути к original/HLS/thumbnail/preview, статус обработки, прогресс и FFmpeg log.
- `views`: уникальные просмотры с ограничением `(video_id, viewer_key)`.

Просмотр засчитывается на детальной странице при первом нажатии Play. Frontend хранит `viewer_key` и отметку просмотренного видео в `localStorage`, а backend дополнительно защищает счётчик уникальным индексом в MySQL.

## Тесты

После `composer install` в корне репозитория (или `docker compose exec app composer install`):

```bash
composer test
```

Запускаются только unit-тесты (`tests/Unit/`, в первую очередь доменная модель `Video`).

Интеграционные smoke-тесты к MySQL (пустой `find`, `categoriesWithCounts`) включаются так:

```bash
docker compose exec -e INTEGRATION_DB=1 app composer test:integration
```

Если переменная `INTEGRATION_DB` не задана или БД недоступна, соответствующие тесты помечаются как skipped.

Корреляция запросов и JSON-логи ошибок описаны в разделе «Наблюдаемость» в [GUIDE.md](GUIDE.md).

## Структура

```text
/
  composer.json
  composer.lock
  docker-compose.yml
  docker-compose.prod.yml
  Dockerfile
  bin/
    migrate.php
  database/
    migrations/
  public/
    index.php
    upload.php
    upload_register.php   # JSON: регистрация после чанковой загрузки в Go
    category.php
    router.php
    status.php
    health.php
    view.php
    watch.php
    assets/
    storage/
      originals/
      hls/
      thumbnails/
      previews/
  src/
    Config/
      AppConfig.php       # в т.ч. UPLOAD_SERVICE_PUBLIC_URL
      UploadLimits.php
    VideoContainerRules.php   # whitelist расширений и MIME
    VideoUploadRegistration.php
    Database.php
    VideoRepository.php
    VideoProcessor.php
    QueueConnection.php
    QueuePublisher.php
    RequestContext.php
    helpers.php
  upload-service/
    main.go
    Dockerfile
    go.mod
  worker/
    worker.py
    requirements.txt
    Dockerfile
```

## Как это работает

### Загрузка (два режима)

1. **Чанки через Go** (если задан `UPLOAD_SERVICE_PUBLIC_URL` у `app`):
   - Браузер: `POST {URL}/v1/uploads` с `filename` и `total_size` → получает `upload_id` и `extension`.
   - Последовательные `PUT …/v1/uploads/{id}/chunk` с заголовком `Content-Range: bytes START-END/TOTAL`.
   - `POST …/v1/uploads/{id}/complete` — файл переименовывается в `storage/originals/{id}.{ext}`.
   - `POST /upload_register.php` (JSON): `upload_id`, `title`, `category_id`, `original_filename`, `original_extension` — проверка файла, `VideoRepository::create`, `QueuePublisher::publishVideo`.

2. **Multipart в PHP** (если URL сервиса загрузки не задан): `upload.php` принимает файл как раньше, валидирует через `VideoContainerRules`, сохраняет в `public/storage/originals/{id}.{ext}`.

Дальше общий pipeline:

3. Запись в MySQL (`videos`, статус `queued`) и публикация `{ video_id }` в RabbitMQ queue `video_transcoding`.
4. Python worker читает job, меняет статус на `processing`, запускает FFmpeg и генерирует `index.m3u8` плюс `.ts` сегменты в `public/storage/hls/{id}/`.
5. После успешной HLS-конвертации worker создаёт thumbnail и короткий silent preview в `public/storage/previews/{id}.mp4`: до 10 равномерных фрагментов по 3 секунды, максимум 30 секунд.
6. Прогресс обработки учитывает обе стадии: HLS-конвертация занимает примерно первые 90%, preview доводит прогресс до 99%, а 100% ставится после завершения всей обработки.
7. После завершения статус меняется на `ready` или `failed`, а лог FFmpeg сохраняется в MySQL.
8. `index.php` показывает слева меню категорий с количеством видео, thumbnail в ленте, категорию в карточке и запускает muted preview при hover/focus, если `preview_path` заполнен.
9. `watch.php` через `status.php` опрашивает статус и после готовности подключает HLS.js player.
10. При первом нажатии Play браузер отправляет просмотр в `view.php`; повторный просмотр тем же `viewer_key` не увеличивает счётчик.

## Категории

Категории хранятся в MySQL table `categories` и создаются миграцией. Главная страница выводит боковое меню с количеством видео в каждой категории. Ссылки ведут на ЧПУ-страницы вида:

```text
/category/music
```

В Docker это работает через `public/router.php`, подключённый к PHP built-in server в `Dockerfile`. Страница категории рендерит `public/category.php`, фильтрует видео по `category.slug` и выводит название категории в `h1`.

## Статусы видео

- `queued`: файл сохранён, задача опубликована в RabbitMQ.
- `processing`: Python worker забрал задачу и выполняет HLS-конвертацию, thumbnail и hover-preview.
- `ready`: HLS playlist, segments и вспомогательные файлы готовы, видео можно смотреть.
- `failed`: публикация в очередь или FFmpeg завершились ошибкой; лог доступен в UI.

## Проверка

Проверить сервисы:

```bash
docker compose ps
```

Проверить PHP-синтаксис:

```bash
docker compose exec app php -l public/upload.php
docker compose exec app php -l public/upload_register.php
docker compose exec app php -l public/index.php
docker compose exec app php -l public/status.php
docker compose exec app php -l public/view.php
docker compose exec app php -l public/watch.php
docker compose exec app php -l src/QueuePublisher.php
```

Проверить Python worker:

```bash
docker compose exec worker python -m py_compile worker/worker.py
```

Проверить HTTP:

```bash
curl -I http://localhost:8080/
curl -sS http://localhost:8095/healthz
```

Проверить таблицы MySQL:

```bash
docker compose exec mysql mysql -uvideo_app -pvideo_app_password video_hls_demo -eSHOW\ TABLES
```

Проверить защиту от повторного просмотра можно через `view.php`: второй запрос с тем же `viewer_key` должен вернуть `created: false`.

## Диагностика

Проверьте FFmpeg внутри worker:

```bash
docker compose exec worker ffmpeg -version
```

Если загрузка работает, но видео не воспроизводится, откройте список видео и посмотрите `FFmpeg log` в карточке. Также проверьте worker:

```bash
docker compose logs worker
```

Если hover-preview не появляется на главной, проверьте, что в MySQL у видео заполнено поле `preview_path`, а файл существует в `public/storage/previews/`.

**Чанковая загрузка:** если в браузере ошибки CORS или сеть до порта upload-service, проверьте `UPLOAD_CORS_ALLOW_ORIGIN` (должен совпадать с origin страницы, включая порт) и доступность `UPLOAD_SERVICE_PUBLIC_URL` с машины пользователя (файрвол, проброс порта на хост).

Если upload не ставит задачу в очередь, проверьте RabbitMQ:

```bash
docker compose logs rabbitmq
```

Если файл `data/videos.json` стал недоступен из WSL после тестов, восстановите владельца через контейнер:

```bash
docker compose run --rm --user root app chown -R 1000:1000 /app/data /app/public/storage
```
