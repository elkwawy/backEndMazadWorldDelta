#!/bin/sh
# Mazad World — Render entrypoint wrapper.
#
# Runs BEFORE the serversideup image's own entrypoint
# (docker-php-serversideup-entrypoint), so everything exported here is
# visible to it, to the entrypoint.d scripts (including the
# 50-laravel-automations script that runs `php artisan migrate --force`
# and `php artisan optimize`), and — via the config cache that optimize
# writes — to the app itself.
#
# Two jobs, both runtime-only (Render injects these values when the
# container starts; they do not exist at image build time):
#
#   1. PORT -> NGINX_HTTP_PORT. Render injects $PORT (default 10000)
#      and requires the container to listen on it. The serversideup
#      nginx config is built from NGINX_HTTP_PORT at container start.
#      An explicitly-set NGINX_HTTP_PORT wins over $PORT.
#
#   2. Aiven CA certificate. Aiven MySQL enforces TLS; PDO needs the CA
#      certificate as a FILE (config/database.php reads its path from
#      MYSQL_ATTR_SSL_CA). The certificate arrives as PEM text in the
#      MYSQL_ATTR_SSL_CA_CONTENT env var (pasted from the Aiven console
#      download). Write it to the path MYSQL_ATTR_SSL_CA points at
#      (default: storage/app/aiven-ca.pem) and export that path, so the
#      AUTORUN migrations and the config cache pick it up. When the
#      content var is absent (local runs, non-TLS databases) this step
#      is a no-op and the existing MYSQL_ATTR_SSL_CA value is untouched.
#
# POSIX sh only (the image's entrypoint sources scripts under /bin/sh).
# Any failure here must stop the container loudly: a half-configured
# start (wrong port, missing CA file) would look like a healthy deploy
# while every request fails.

set -e

# 1. Listen on Render's port.
export NGINX_HTTP_PORT="${NGINX_HTTP_PORT:-${PORT:-8080}}"

# 2. Materialise the Aiven CA certificate, if its content was supplied.
if [ -n "${MYSQL_ATTR_SSL_CA_CONTENT:-}" ]; then
    CA_PATH="${MYSQL_ATTR_SSL_CA:-/var/www/html/storage/app/aiven-ca.pem}"
    CA_DIR=$(dirname "$CA_PATH")
    if [ ! -d "$CA_DIR" ]; then
        mkdir -p "$CA_DIR" || { echo "render-entrypoint: cannot create $CA_DIR for the Aiven CA certificate" >&2; exit 1; }
    fi
    printf '%s' "$MYSQL_ATTR_SSL_CA_CONTENT" > "$CA_PATH" || { echo "render-entrypoint: cannot write Aiven CA certificate to $CA_PATH" >&2; exit 1; }
    chmod 644 "$CA_PATH"
    export MYSQL_ATTR_SSL_CA="$CA_PATH"
    echo "render-entrypoint: Aiven CA certificate written to $CA_PATH"
elif [ -n "${MYSQL_ATTR_SSL_CA:-}" ] && [ ! -f "$MYSQL_ATTR_SSL_CA" ]; then
    echo "render-entrypoint: WARNING: MYSQL_ATTR_SSL_CA is set to $MYSQL_ATTR_SSL_CA but that file does not exist; the database connection will fail. Set MYSQL_ATTR_SSL_CA_CONTENT to the Aiven CA certificate PEM text." >&2
fi

# 3. Hand over to the image's own entrypoint (S6 + nginx + php-fpm).
exec docker-php-serversideup-entrypoint "$@"
