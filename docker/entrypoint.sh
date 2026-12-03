#!/bin/sh
set -e
cd /var/www/html

# Wait for the host MySQL to accept connections (up to ~60s)
if [ -n "$DB_HOST" ]; then
  echo "[bro360] waiting for MySQL at ${DB_HOST}:${DB_PORT:-3306} ..."
  i=0
  until php -r '
      try {
        new PDO("mysql:host=".getenv("DB_HOST").";port=".(getenv("DB_PORT") ?: 3306).";dbname=".getenv("DB_DATABASE"),
                getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
        exit(0);
      } catch (Throwable $e) { fwrite(STDERR, $e->getMessage()."\n"); exit(1); }' ; do
    i=$((i+1))
    if [ "$i" -ge 30 ]; then echo "[bro360] MySQL not reachable, starting anyway"; break; fi
    sleep 2
  done
fi

# Only the web container prepares the app; queue/scheduler skip it
if [ "${CONTAINER_ROLE:-app}" = "app" ]; then
  php artisan package:discover --ansi || true
  if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force
  fi
  # Reference data (roles, permissions, status lists) is safe to re-run.
  # Demo data follows SEED_DEMO_DATA, else the System mode (Demo seeds it,
  # Production never does): see database/seeders/DatabaseSeeder.php.
  # Change the mode with: php artisan bro360:mode demo|production
  if [ "${RUN_SEEDERS:-false}" = "true" ]; then
    php artisan db:seed --force
  fi
  php artisan bro360:mode 2>/dev/null | head -n 1 || true
  php artisan optimize:clear >/dev/null 2>&1 || true
  if [ "${APP_ENV:-local}" != "local" ]; then
    php artisan config:cache && php artisan route:cache && php artisan view:cache
  fi
fi

exec "$@"
