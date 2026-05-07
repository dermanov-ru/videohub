#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

echo "Deleting video records from MySQL..."
docker compose exec -T mysql mysql \
  -u video_app \
  -pvideo_app_password \
  video_hls_demo \
  -e "DELETE FROM views; DELETE FROM videos;"

echo "Deleting video files from public/storage..."
docker compose exec -T app sh -lc '
  rm -rf /app/public/storage/originals/* \
         /app/public/storage/hls/* \
         /app/public/storage/thumbnails/* \
         /app/public/storage/previews/*
'

echo "All videos and generated files have been removed."
