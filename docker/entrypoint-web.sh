#!/bin/sh
set -e

# При запуске в docker-compose у /app/vendor обычно примонтирован volume.
# Если volume пустой, классы из composer-зависимостей (например php-amqplib)
# не будут найдены. Подстрахуемся и установим зависимости при первом старте.
if [ ! -f "/app/vendor/autoload.php" ]; then
  echo "[entrypoint] vendor/autoload.php missing; running composer install..."
  composer install --prefer-dist --no-interaction --optimize-autoloader
fi

# php-fpm в фоне (несколько воркеров — параллельные XHR от SPA и сегменты HLS не блокируют друг друга).
php-fpm
exec nginx -g 'daemon off;'
