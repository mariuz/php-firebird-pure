#!/usr/bin/env bash
# Run a command in the PHP image, with the project mounted at /app, on the servers' network.
# Usage: docker/php.sh php tests/smoke.php      PHP_IMAGE=fbpure-php:8.2 docker/php.sh vendor/bin/phpunit
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
exec docker run --rm --network fbpure -v "$here":/app -w /app \
  -e FB_HOST="${FB_HOST:-fbpure-fb5}" -e FB_PORT="${FB_PORT:-3050}" \
  -e FB_USER="${FB_USER:-SYSDBA}" -e FB_PASSWORD="${FB_PASSWORD:-masterkey}" \
  -e FB_DIR="${FB_DIR:-/var/lib/firebird/data}" -e FBPURE_BIGINT="${FBPURE_BIGINT:-}" \
  -e FB_AUTH_PLUGIN="${FB_AUTH_PLUGIN:-}" -e FB_LEGACY_HOST="${FB_LEGACY_HOST:-}" -e FB_CRYPT_HOST="${FB_CRYPT_HOST:-}" -e FB_MAX_PROTOCOL="${FB_MAX_PROTOCOL:-}" \
  "${PHP_IMAGE:-fbpure-php:8.6}" "$@"
