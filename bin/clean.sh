#Добавил скрипт bin/clean.sh, который умеет:
#
#--db: полностью пересоздать MySQL-базу (drop/create) и прогнать php bin/migrate.php
#--files: очистить public/storage/{originals,hls,thumbnails,previews} (при этом оставляет .gitkeep)
#--all: сделать и БД, и файлы
#Запуск:
#
#bin/clean.sh --all
## или без подтверждения:
#bin/clean.sh --all --yes

#!/usr/bin/env bash
set -euo pipefail

usage() {
  cat <<'EOF'
Usage:
  bin/clean.sh --all [--yes]
  bin/clean.sh --db [--yes]
  bin/clean.sh --files [--yes]

What it does:
  --db     Drops and recreates the MySQL database used by Docker Compose, then runs migrations.
  --files  Clears public/storage/{originals,hls,thumbnails,previews} but keeps .gitkeep files.
  --all    Runs both --db and --files.

Safety:
  Refuses to run with COMPOSE_FILE containing "prod" unless ALLOW_PROD=1 is set.
  Requires confirmation unless --yes is provided.

Examples:
  bin/clean.sh --all --yes
  ALLOW_PROD=1 bin/clean.sh --db
EOF
}

MODE_DB=0
MODE_FILES=0
ASSUME_YES=0

if [[ $# -eq 0 ]]; then
  usage
  exit 1
fi

while [[ $# -gt 0 ]]; do
  case "$1" in
    --db) MODE_DB=1; shift ;;
    --files) MODE_FILES=1; shift ;;
    --all) MODE_DB=1; MODE_FILES=1; shift ;;
    --yes|-y) ASSUME_YES=1; shift ;;
    -h|--help) usage; exit 0 ;;
    *)
      echo "Unknown аргумент: $1" >&2
      usage
      exit 1
      ;;
  esac
done

if [[ $MODE_DB -eq 0 && $MODE_FILES -eq 0 ]]; then
  echo "Нужно указать один из режимов: --db, --files или --all" >&2
  usage
  exit 1
fi

COMPOSE_BIN=(docker compose)

if ! command -v docker >/dev/null 2>&1; then
  echo "docker не найден в PATH" >&2
  exit 1
fi

if [[ "${COMPOSE_FILE:-}" == *prod* ]] && [[ "${ALLOW_PROD:-0}" != "1" ]]; then
  echo "Отказ: похоже вы запускаете prod compose (COMPOSE_FILE=${COMPOSE_FILE})." >&2
  echo "Если вы уверены, запустите с ALLOW_PROD=1" >&2
  exit 1
fi

if [[ $ASSUME_YES -ne 1 ]]; then
  echo "ВНИМАНИЕ: это удалит данные."
  echo "- DB: полностью пересоздаст базу MySQL (если выбран --db/--all)"
  echo "- Files: удалит файлы из public/storage/* (если выбран --files/--all)"
  read -r -p "Продолжить? (yes/no) " ans
  if [[ "$ans" != "yes" ]]; then
    echo "Отменено."
    exit 0
  fi
fi

reset_db() {
  local db="${MYSQL_DATABASE:-video_hls_demo}"
  local root_pass="${MYSQL_ROOT_PASSWORD:-root_password}"

  echo "Сброс MySQL базы: ${db}"
  "${COMPOSE_BIN[@]}" exec -T mysql sh -lc "mysql -uroot -p\"${root_pass}\" -e \"DROP DATABASE IF EXISTS \\\`${db}\\\`; CREATE DATABASE \\\`${db}\\\` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\""

  echo "Запуск миграций (bin/migrate.php)"
  "${COMPOSE_BIN[@]}" exec -T app php bin/migrate.php
}

clean_storage_dir() {
  local dir="$1"
  if [[ ! -d "$dir" ]]; then
    return 0
  fi

  # Remove everything inside, but keep .gitkeep.
  find "$dir" -mindepth 1 -maxdepth 1 ! -name '.gitkeep' -exec rm -rf {} +
}

reset_files() {
  echo "Очистка public/storage/* (кроме .gitkeep)"
  clean_storage_dir "public/storage/originals"
  clean_storage_dir "public/storage/hls"
  clean_storage_dir "public/storage/thumbnails"
  clean_storage_dir "public/storage/previews"
}

if [[ $MODE_DB -eq 1 ]]; then
  reset_db
fi

if [[ $MODE_FILES -eq 1 ]]; then
  reset_files
fi

echo "Готово."

