#!/usr/bin/env bash
# Выкладка videohub на VM (домашний Proxmox). Боевая копия: /srv/videohub-deploy/release.sh.
#
#   release.sh <каталог с исходниками> <тег>      — собрать, проверить, выкатить
#   release.sh --rollback [<тег>]                  — вернуть прошлый (или указанный) тег
#
# Зовёт GitHub Actions на self-hosted runner (job deploy в .github/workflows/deploy.yml)
# или человек руками. Данные и пароли: $VIDEOHUB_DATA (по умолчанию /srv/videohub), там же .env.
# При провале проверки после выкладки сам возвращает прошлый тег.
set -euo pipefail

DATA=${VIDEOHUB_DATA:-/srv/videohub}
STATE=$DATA/deploy
PROJECT=videohub
KEEP=3
log() { echo "[release $(date +%H:%M:%S)] $*"; }

compose() {
  # $1 — каталог с docker-compose.prod.yml; остальное — аргументы compose
  local src=$1; shift
  docker compose -p "$PROJECT" -f "$src/docker-compose.prod.yml" --env-file "$DATA/.env" "$@"
}

healthy() {
  local bind
  bind=$(grep -E '^VIDEOHUB_BIND=' "$DATA/.env" | cut -d= -f2)
  for _ in $(seq 1 30); do
    body=$(curl -fsS --max-time 5 "http://${bind:-127.0.0.1}:8104/health.php" 2>/dev/null) && grep -q ok <<<"$body" && \
      curl -fsS -o /dev/null --max-time 5 "http://${bind:-127.0.0.1}:8104/api/config" && \
      curl -fsS -o /dev/null --max-time 5 "http://${bind:-127.0.0.1}:8105/healthz" && return 0
    sleep 2
  done
  return 1
}

up() {
  # $1 — тег, $2 — каталог с compose (у каждого тега своя копия в $STATE/<тег>)
  IMAGE_TAG=$1 compose "$2" up -d --no-build --remove-orphans
}

mkdir -p "$STATE"

if [[ ${1:-} == --rollback ]]; then
  tag=${2:-$(cat "$STATE/previous" 2>/dev/null || true)}
  [[ -n $tag && -d $STATE/$tag ]] || { log "некуда откатываться"; exit 1; }
  log "откат на $tag"
  up "$tag" "$STATE/$tag"
  healthy || { log "после отката проверка не прошла"; exit 1; }
  cat "$STATE/current" > "$STATE/previous" 2>/dev/null || true
  echo "$tag" > "$STATE/current"
  log "откат готов: $tag"
  exit 0
fi

SRC=${1:?каталог с исходниками}
TAG=${2:?тег}
[[ $TAG =~ ^[0-9a-f]{7,40}$ ]] || { log "странный тег: $TAG"; exit 1; }
prev=$(cat "$STATE/current" 2>/dev/null || true)

log "сборка $TAG"
IMAGE_TAG=$TAG compose "$SRC" build --pull

log "юнит-тесты в образе"
docker run --rm --entrypoint vendor/bin/phpunit "videohub-app:$TAG" --testsuite unit --no-progress

mkdir -p "$STATE/$TAG"
cp "$SRC/docker-compose.prod.yml" "$STATE/$TAG/docker-compose.prod.yml"

log "выкладка $TAG (было: ${prev:-нет})"
up "$TAG" "$STATE/$TAG"
IMAGE_TAG=$TAG compose "$STATE/$TAG" exec -T app php bin/migrate.php

if ! healthy; then
  log "проверка не прошла"
  if [[ -n $prev && -d $STATE/$prev ]]; then
    log "откатил на $prev"
    up "$prev" "$STATE/$prev"
  fi
  exit 1
fi

[[ -n $prev && $prev != "$TAG" ]] && echo "$prev" > "$STATE/previous"
echo "$TAG" > "$STATE/current"
log "готово: $TAG"

# чистка: держим последние $KEEP тегов, остальные образы и каталоги удаляем
mapfile -t old < <(ls -1t "$STATE" | grep -E '^[0-9a-f]{7,40}$' | tail -n +$((KEEP + 1)))
for t in "${old[@]}"; do
  [[ $t == "$TAG" || $t == "$prev" ]] && continue
  docker image rm "videohub-app:$t" "videohub-worker:$t" "videohub-uploader:$t" >/dev/null 2>&1 || true
  rm -rf "${STATE:?}/$t"
done
docker builder prune -f --filter until=72h >/dev/null 2>&1 || true
