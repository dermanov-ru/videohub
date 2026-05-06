# PHP Video HLS Demo

Минимальный учебный проект: загрузка MP4, сохранение оригинала, конвертация в HLS через FFmpeg и воспроизведение через HLS.js.

Подробное описание архитектуры и flow находится в [GUIDE.md](GUIDE.md).

## Требования

- Docker Compose

Для запуска без Docker:

- PHP 8+
- FFmpeg в `PATH`
- Браузер с поддержкой HLS.js

## Запуск

Через Docker Compose:

```bash
cd video-hls-demo
docker compose up --build -d
```

Откройте http://localhost:8080.

Локально без Docker:

```bash
cd video-hls-demo
php -S localhost:8000 -t public
```

Загрузите MP4-файл и дождитесь окончания конвертации. После успешной обработки видео откроется на странице просмотра.

## Структура

```text
video-hls-demo/
  public/
    index.php
    upload.php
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
    helpers.php
```

## Как Это Работает

1. `upload.php` принимает MP4-файл, валидирует upload и сохраняет оригинал в `public/storage/originals/`.
2. `VideoRepository` создаёт запись в `data/videos.json` со статусом `processing`.
3. `VideoProcessor` запускает FFmpeg и генерирует `index.m3u8` плюс `.ts` segments в `public/storage/hls/{id}/`.
4. После завершения статус меняется на `ready` или `failed`, а лог FFmpeg сохраняется в JSON.
5. `watch.php` подключает HLS.js и воспроизводит generated playlist.

## Диагностика

Проверьте FFmpeg:

```bash
ffmpeg -version
```

Если загрузка работает, но видео не воспроизводится, откройте список видео и посмотрите `FFmpeg log` в карточке. Для локального demo конвертация выполняется синхронно в процессе HTTP-запроса; для production такую работу нужно выносить в queue/worker.
