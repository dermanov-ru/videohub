#!/bin/sh
set -e
# php-fpm в фоне (несколько воркеров — параллельные XHR от SPA и сегменты HLS не блокируют друг друга).
php-fpm
exec nginx -g 'daemon off;'
