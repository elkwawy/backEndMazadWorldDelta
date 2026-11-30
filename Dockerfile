# Mazad World backend — Render free Docker web service
#
# Base image: serversideup/php:8.3-fpm-nginx
#   PHP 8.3 + PHP-FPM + nginx in one container, supervised by S6 Overlay,
#   runs as www-data. Ships with Composer 2 and pdo_mysql, mbstring,
#   opcache, pcntl, redis, zip (see serversideup docs "Default
#   configurations"). No extra PHP extensions need installing.
#
# How this image is meant to be driven (all documented serversideup
# behaviour — see RENDER.md for the full deploy notes):
#   * Render injects $PORT at RUNTIME (default 10000). The wrapper
#     entrypoint below maps it onto NGINX_HTTP_PORT before the image's
#     own entrypoint builds the nginx config.
#   * AUTORUN_ENABLED=true makes the image run, at container start:
#     `php artisan storage:link`, `php artisan migrate --force`, then
#     `php artisan optimize` (config/route/view cache) — with the
#     RUNTIME env vars present. That is why config is deliberately NOT
#     cached at build time: a build-time `config:cache` would bake the
#     build-time values and ignore Render's env vars (APP_KEY, DB_*,
#     FRONTEND_URL, ...). Render free web services do NOT support
#     preDeployCommand, so migrations run here instead (idempotent —
#     safe to re-run on every wake-up after spin-down).

FROM serversideup/php:8.3-fpm-nginx

# Production defaults (all overridable from the Render dashboard):
#   AUTORUN_ENABLED — run storage:link + migrate --force + optimize at
#     container start (see header comment; no preDeployCommand on free).
#   PHP_OPCACHE_ENABLE — opcache on in production.
#   PHP_MEMORY_LIMIT — sized for the 512 MB free instance (nginx + FPM
#     share the container; 256M leaves headroom).
#   SSL_MODE — off: Render terminates TLS at its proxy and forwards
#     plain HTTP to the container.
#   HEALTHCHECK_PATH — Laravel's built-in health endpoint (registered
#     in bootstrap/app.php via withRouting(health: '/up')).
ENV AUTORUN_ENABLED=true \
    PHP_OPCACHE_ENABLE=1 \
    PHP_MEMORY_LIMIT=256M \
    SSL_MODE=off \
    HEALTHCHECK_PATH=/up

WORKDIR /var/www/html

# Build as root (composer install + file ownership). The image runs as
# www-data at runtime (its own default), restored at the end.
USER root

# App code. See .dockerignore: vendor, node_modules, .env files, tests,
# local logs/caches and the public/storage symlink are NOT copied.
COPY --chown=www-data:www-data . /var/www/html

# Production dependencies only, then prepare the writable directories
# (they may be empty in the build context because .dockerignore strips
# their contents). storage/ and bootstrap/cache/ must belong to
# www-data: AUTORUN's storage:link writes into public/, and
# `php artisan optimize` writes bootstrap/cache/config.php.
RUN composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader \
    && composer clear-cache \
    && mkdir -p storage/app storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# Render entrypoint wrapper (see docker/render-entrypoint.sh): maps
# Render's runtime $PORT to the nginx listen port and materialises the
# Aiven CA certificate, then hands over to the image's own entrypoint.
COPY --chmod=755 docker/render-entrypoint.sh /usr/local/bin/render-entrypoint.sh

USER www-data

ENTRYPOINT ["render-entrypoint.sh"]
CMD ["/init"]
