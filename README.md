# PHP Video HLS Demo

Минимальный учебный проект: загрузка MP4, постановка задачи в RabbitMQ, фоновая конвертация в HLS через Python worker + FFmpeg и воспроизведение через HLS.js.

Подробное описание архитектуры и flow находится в [GUIDE.md](GUIDE.md).

## Требования

- Docker Compose

Docker Compose является основным способом запуска, потому что проект состоит из трёх сервисов: PHP web app, RabbitMQ и Python worker.

Для ручного запуска без Docker понадобятся:

- PHP 8+
- FFmpeg в `PATH`
- RabbitMQ
- Composer dependencies из `composer.json`
- Python 3.12+ и зависимости из `worker/requirements.txt`
- Браузер с поддержкой HLS.js

## Запуск

Через Docker Compose:

```bash
cd video-hls-demo
docker compose up --build -d
```

Откройте http://localhost:8080.

RabbitMQ Management UI доступен по адресу http://localhost:15672.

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
```

Локально без Docker:

```bash
cd video-hls-demo
php -S localhost:8000 -t public
```

Загрузите MP4-файл. Upload быстро сохранит файл, поставит job в очередь и откроет страницу статуса. После обработки worker-ом страница автоматически обновится и покажет player.

## Сервисы

- `app`: PHP 8.3 web-приложение, принимает upload, пишет metadata и публикует job в RabbitMQ.
- `worker`: Python consumer, читает очередь `video_transcoding`, запускает FFmpeg и обновляет статусы.
- `rabbitmq`: брокер очереди и Management UI.

## Структура

```text
video-hls-demo/
  composer.json
  composer.lock
  docker-compose.yml
  Dockerfile
  public/
    index.php
    upload.php
    status.php
    watch.php
    assets/
    storage/
      originals/
      hls/
  data/
    videos.json
  src/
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

1. `upload.php` принимает MP4-файл, валидирует upload и сохраняет оригинал в `public/storage/originals/`.
2. `VideoRepository` создаёт запись в `data/videos.json` со статусом `queued`.
3. `QueuePublisher` публикует `{ video_id }` в RabbitMQ queue `video_transcoding`.
4. Python worker читает job, меняет статус на `processing`, запускает FFmpeg и генерирует `index.m3u8` плюс `.ts` segments в `public/storage/hls/{id}/`.
5. После завершения статус меняется на `ready` или `failed`, а лог FFmpeg сохраняется в JSON.
6. `watch.php` через `status.php` опрашивает статус и после готовности подключает HLS.js player.

## Статусы Видео

- `queued`: файл сохранён, задача опубликована в RabbitMQ.
- `processing`: Python worker забрал задачу и выполняет FFmpeg-конвертацию.
- `ready`: HLS playlist и segments готовы, видео можно смотреть.
- `failed`: публикация в очередь или FFmpeg завершились ошибкой; лог доступен в UI.

## Проверка

Проверить сервисы:

```bash
docker compose ps
```

Проверить PHP-синтаксис:

```bash
docker compose exec app php -l public/upload.php
docker compose exec app php -l public/status.php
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

## Диагностика

Проверьте FFmpeg внутри worker:

```bash
docker compose exec worker ffmpeg -version
```

Если загрузка работает, но видео не воспроизводится, откройте список видео и посмотрите `FFmpeg log` в карточке. Также проверьте worker:

```bash
docker compose logs worker
```

Если upload не ставит задачу в очередь, проверьте RabbitMQ:

```bash
docker compose logs rabbitmq
```

Если файл `data/videos.json` стал недоступен из WSL после тестов, восстановите владельца через контейнер:

```bash
docker compose run --rm --user root app chown -R 1000:1000 /app/data /app/public/storage
```
