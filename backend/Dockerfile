# syntax=docker/dockerfile:1
# Vendor stage: production deps only. Scripts run later (they need ext-mongodb).
FROM docker.io/library/composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/cache composer install --no-dev --no-scripts --no-autoloader \
    --no-interaction --prefer-dist --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --no-scripts --optimize --classmap-authoritative

# Runtime: FrankenPHP = Caddy + PHP in one process (no nginx/php-fpm pair, no supervisor).
FROM docker.io/dunglas/frankenphp:1-php8.3-alpine
RUN install-php-extensions mongodb gd opcache intl \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'opcache.validate_timestamps=0\nexpose_php=0\nmemory_limit=128M\n' > "$PHP_INI_DIR/conf.d/zz-app.ini" \
 && adduser -D -u 1000 app \
 && mkdir -p /firmador-uploads \
 && chown -R app:app /config/caddy /data/caddy /firmador-uploads
WORKDIR /app
COPY --from=vendor --chown=app:app /app /app
USER app
RUN php artisan package:discover --ansi
# Plain HTTP on :8000; only reachable inside the compose network (Next.js BFF is the only client).
ENV SERVER_NAME=:8000 APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr
EXPOSE 8000
# optimize at start so the cached config reflects the container's runtime env.
CMD ["sh", "-c", "php artisan optimize && exec frankenphp run --config /etc/caddy/Caddyfile"]
