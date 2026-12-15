#!/usr/bin/env bash
# Run on the server after rsync. .env stays on the server and is never committed.
set -euo pipefail
cd "$(dirname "$0")/.."
if [[ ! -f .env ]]; then
  echo "ERROR: .env missing. Copy .env.example once on the server."
  exit 1
fi
composer install --no-dev --optimize-autoloader --no-interaction
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache || true
php artisan storage:link 2>/dev/null || true
# WebP/AVIF copies for project images that do not have them yet; originals are kept
php artisan projects:optimize-images || true
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true
if command -v systemctl >/dev/null 2>&1; then
  sudo systemctl reload php8.2-fpm 2>/dev/null || sudo systemctl reload php-fpm 2>/dev/null || true
fi
echo "Post-deploy finished."
