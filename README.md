# PHP Video HLS Demo

Минимальный учебный проект: загрузка MP4, постановка задачи в RabbitMQ, фоновая конвертация в HLS через Python worker + FFmpeg, генерация коротких preview для ленты и воспроизведение через HLS.js.

Подробное описание архитектуры и flow находится в [GUIDE.md](GUIDE.md).

## Требования

- Docker Compose

Docker Compose является основным способом запуска, потому что проект состоит из четырёх сервисов: PHP web app, MySQL, RabbitMQ и Python worker.

Для ручного запуска без Docker понадобятся:

- PHP 8.5+
- FFmpeg в `PATH`
- MySQL
- RabbitMQ
- Composer dependencies из `composer.json`
- Python 3.12+ и зависимости из `worker/requirements.txt`
- Браузер с поддержкой HLS.js

## Запуск

Через Docker Compose:

```bash
cd video-hls-demo
docker compose up --build -d
docker compose exec app php bin/migrate.php
```

Откройте http://localhost:8080.

RabbitMQ Management UI доступен по адресу http://localhost:15672.

MySQL доступен внутри Compose как `mysql:3306`. База по умолчанию: `video_hls_demo`.

Лог web-приложения:

```bash
docker compose logs -f app
```

Лог worker-а:

```bash
docker compose logs -f worker
```

Остановка:

```bash
docker compose down
```

Пересборка после изменения Dockerfile или зависимостей:

```bash
docker compose up --build -d
docker compose exec app php bin/migrate.php
```

Локально без Docker:

```bash
cd video-hls-demo
php -S localhost:8000 -t public
```

Загрузите MP4-файл. Upload быстро сохранит файл, поставит job в очередь и откроет страницу статуса. После обработки worker-ом страница автоматически обновится и покажет player, а на главной появится hover-preview без звука.

## Сервисы

- `app`: PHP 8.5 web-приложение, принимает upload, пишет metadata в MySQL и публикует job в RabbitMQ.
- `worker`: Python consumer, читает очередь `video_transcoding`, запускает FFmpeg, генерирует HLS/thumbnail/preview и обновляет статусы в MySQL.
- `rabbitmq`: брокер очереди и Management UI.
- `mysql`: хранит метаданные видео и уникальные просмотры.

## Миграции И Данные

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

## Структура

```text
video-hls-demo/
  composer.json
  composer.lock
  docker-compose.yml
  Dockerfile
  bin/
    migrate.php
  database/
    migrations/
  public/
    index.php
    upload.php
    category.php
    router.php
    status.php
    view.php
    watch.php
    assets/
    storage/
      originals/
      hls/
      thumbnails/
      previews/
  src/
    Database.php
    VideoRepository.php
    VideoProcessor.php
    QueueConnection.php
    QueuePublisher.php
    helpers.php
  worker/
    worker.py
    requirements.txt
    Dockerfile
```

## Как Это Работает

1. `upload.php` принимает MP4-файл, категорию видео, валидирует upload и сохраняет оригинал в `public/storage/originals/`.
2. `VideoRepository` создаёт запись в MySQL table `videos` со статусом `queued` и выбранным `category_id`.
3. `QueuePublisher` публикует `{ video_id }` в RabbitMQ queue `video_transcoding`.
4. Python worker читает job, меняет статус на `processing`, запускает FFmpeg и генерирует `index.m3u8` плюс `.ts` segments в `public/storage/hls/{id}/`.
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

## Статусы Видео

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

Если upload не ставит задачу в очередь, проверьте RabbitMQ:

```bash
docker compose logs rabbitmq
```

Если файл `data/videos.json` стал недоступен из WSL после тестов, восстановите владельца через контейнер:

```bash
docker compose run --rm --user root app chown -R 1000:1000 /app/data /app/public/storage
```
