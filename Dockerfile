FROM node:22-bookworm-slim AS frontend
WORKDIR /app/frontend
COPY frontend/package.json ./
RUN npm install --no-audit --no-fund
COPY frontend/ ./
RUN npm run build

FROM php:8.5-fpm-bookworm

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx ffmpeg git unzip \
    && rm -rf /var/lib/apt/lists/* \
    && rm -f /etc/nginx/sites-enabled/default

RUN docker-php-ext-install pdo_mysql sockets

# Пользователь с UID/GID 1000 — совпадает с типичным владельцем bind-mount `.:/app`
RUN groupadd --gid 1000 appuser \
    && useradd --uid 1000 --gid 1000 --create-home --shell /bin/bash appuser

RUN sed -i 's/^user www-data;/user appuser;/' /etc/nginx/nginx.conf

COPY docker/php.ini /usr/local/etc/php/conf.d/video-hls-demo.ini
COPY docker/nginx-app.conf /etc/nginx/conf.d/default.conf
COPY docker/entrypoint-web.sh /usr/local/bin/entrypoint-web.sh
RUN chmod +x /usr/local/bin/entrypoint-web.sh

# Заменяем пул по умолчанию (слушает 9000, воркеры под appuser)
RUN rm -f /usr/local/etc/php-fpm.d/docker.conf /usr/local/etc/php-fpm.d/zz-docker.conf
COPY docker/php-fpm-www.conf /usr/local/etc/php-fpm.d/www.conf

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --prefer-dist --no-interaction --optimize-autoloader

COPY . .

# data/videos.json in the repo is pre-MySQL demo metadata. bin/migrate.php imports it on every
# release (INSERT IGNORE), so in the image it must be empty, otherwise deleted demo videos come back.
RUN echo '[]' > data/videos.json

COPY --from=frontend /app/public/index.html public/index.html
COPY --from=frontend /app/public/vite public/vite

EXPOSE 8000

ENTRYPOINT ["/usr/local/bin/entrypoint-web.sh"]
