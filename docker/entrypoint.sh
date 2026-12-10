#!/usr/bin/env sh
set -e

cd /var/www/html

# Map DATABASE_URL to DB_URL automatically for Railway, Render, Fly.io, and Neon Postgres
if [ -z "${DB_URL:-}" ] && [ -n "${DATABASE_URL:-}" ]; then
  export DB_URL="${DATABASE_URL}"
fi

if [ "${APP_ENV:-production}" = "production" ] && [ -z "${APP_KEY:-}" ]; then
  echo "ERROR: APP_KEY must be configured when APP_ENV=production." >&2
  exit 1
fi

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
  SQLITE_PATH="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
  mkdir -p "$(dirname "${SQLITE_PATH}")"
  touch "${SQLITE_PATH}"
fi

mkdir -p \
  storage/framework/cache/data \
  storage/framework/sessions \
  storage/framework/views \
  storage/logs \
  bootstrap/cache

php artisan config:cache
php artisan route:cache
php artisan view:cache

ROLE="${CONTAINER_ROLE:-web}"

if [ "${ROLE}" = "web" ] && [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
  php artisan migrate --force
  php artisan ledger:sync-starter-rules
fi

if [ "${ROLE}" = "worker" ]; then
  exec php artisan queue:work --tries=3 --timeout=60 --sleep=3
fi

if [ "${ROLE}" = "scheduler" ]; then
  exec php artisan schedule:work
fi

exec php artisan serve --host=0.0.0.0 --port="${PORT:-8080}"
