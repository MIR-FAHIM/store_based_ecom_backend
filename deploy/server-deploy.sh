#!/usr/bin/env bash
# Runs ON THE cPANEL SERVER, from the project folder, after the new code is pulled.
# Called by .github/workflows/deploy.yml. Can also be run by hand in cPanel Terminal:
#   cd <project folder> && bash deploy/server-deploy.sh            # no migrations
#   cd <project folder> && RUN_MIGRATIONS=1 bash deploy/server-deploy.sh
set -euo pipefail

PHP_BIN="${PHP_BIN:-php}"
RUN_MIGRATIONS="${RUN_MIGRATIONS:-0}"

echo "== Commit now live: $(git log -1 --format='%h %s')"
echo "== PHP: $($PHP_BIN -r 'echo PHP_VERSION;')"

# Dependencies: only if composer is available on the server.
if command -v composer >/dev/null 2>&1; then
  echo "== composer install --no-dev"
  "$PHP_BIN" "$(command -v composer)" install --no-dev --optimize-autoloader --no-interaction --no-progress
elif [ -f composer.phar ]; then
  echo "== php composer.phar install --no-dev"
  "$PHP_BIN" composer.phar install --no-dev --optimize-autoloader --no-interaction --no-progress
else
  echo "!! composer not found on server: skipping dependency install (vendor/ left as is)."
fi

if [ "$RUN_MIGRATIONS" = "1" ]; then
  echo "== php artisan migrate --force"
  "$PHP_BIN" artisan migrate --force
else
  echo "== Migrations skipped. To apply: in cPanel Terminal, RUN_MIGRATIONS=1 bash deploy/server-deploy.sh"
  "$PHP_BIN" artisan migrate:status --pending 2>/dev/null | tail -n 20 || true
fi

echo "== Rebuilding caches"
"$PHP_BIN" artisan optimize:clear
if ! "$PHP_BIN" artisan optimize; then
  echo "!! artisan optimize failed: clearing caches so the app runs uncached."
  "$PHP_BIN" artisan optimize:clear
fi

# Record what is live, for checking from outside: https://myzooapi.myzoo.asia/public/deployed.txt
printf '%s %s\n' "$(git rev-parse --short HEAD)" "$(date -u +%FT%TZ)" > public/deployed.txt
echo "== Deploy finished: $(cat public/deployed.txt)"
