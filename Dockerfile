# syntax=docker/dockerfile:1.7

# The vendor, codegen and frontend stages produce the same files on every
# architecture, so they run once on the build machine's own platform and are
# copied into each target image. Only the runtime stage is built per platform.

# ----- Stage 1: PHP dependencies -----
FROM --platform=$BUILDPLATFORM composer:2 AS vendor
WORKDIR /app

ENV COMPOSER_CACHE_DIR=/tmp/composer-cache

COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --prefer-dist \
    --optimize-autoloader

# ----- Stage 2: Generate wayfinder + typescript artifacts -----
FROM --platform=$BUILDPLATFORM dunglas/frankenphp:1.13.4-php8.4-alpine@sha256:3a08d1149de6ae3df14058c6059ce5dbce0b64263c692b83f071b56a2df31d7b AS codegen
WORKDIR /app

RUN install-php-extensions bcmath intl pcntl pdo_mysql pdo_pgsql redis sodium zip

COPY --from=vendor /app/vendor ./vendor
COPY . .

RUN cp .env.example .env \
    && php artisan key:generate --force \
    && php artisan wayfinder:generate --with-form --path=resources/js/wayfinder \
    && php artisan typescript:enums || true

# ----- Stage 3: Frontend build -----
FROM --platform=$BUILDPLATFORM node:22-alpine AS frontend
WORKDIR /app

ENV DOCKER=1

RUN corepack enable

COPY package.json pnpm-lock.yaml ./
RUN --mount=type=cache,target=/root/.local/share/pnpm/store \
    pnpm install --frozen-lockfile

COPY resources ./resources
COPY public ./public
COPY vite.config.ts tsconfig.json ./
COPY routes ./routes
COPY app ./app
COPY --from=codegen /app/resources/js/wayfinder ./resources/js/wayfinder

RUN pnpm run build

# ----- Stage 4: Runtime -----
FROM dunglas/frankenphp:1.13.4-php8.4-alpine@sha256:3a08d1149de6ae3df14058c6059ce5dbce0b64263c692b83f071b56a2df31d7b AS runtime

ENV SERVER_NAME=:80 \
    APP_ENV=production \
    APP_DEBUG=false \
    OCTANE_SERVER=frankenphp

RUN apk add --no-cache \
        git \
        unzip \
        icu-data-full \
        libzip \
        supervisor \
    && install-php-extensions \
        bcmath \
        gd \
        intl \
        opcache \
        pcntl \
        pdo_mysql \
        pdo_pgsql \
        redis \
        sodium \
        zip

# mysqlnd waits 24h by default for a reply, so a dead connection (dropped by
# the server or the network without a reset) pins a PHP thread for a day.
# 30s matches max_execution_time; the read then fails with "2006 MySQL server
# has gone away", which Laravel treats as a lost connection and reconnects.
RUN echo "mysqlnd.net_read_timeout = 30" > "$PHP_INI_DIR/conf.d/zz-mysqlnd.ini"

# Stop advertising the exact PHP version in an X-Powered-By header on every
# response, which tells scanners which known vulnerabilities to try.
RUN echo "expose_php = Off" > "$PHP_INI_DIR/conf.d/zz-expose-php.ini"

WORKDIR /app

RUN cat > /usr/local/bin/docker-entrypoint <<'EOF'
#!/bin/sh
set -e

cd /app

mkdir -p \
    /app/storage/app/public \
    /app/storage/framework/cache/data \
    /app/storage/framework/sessions \
    /app/storage/framework/views \
    /app/storage/logs \
    /app/bootstrap/cache

chown -R www-data:www-data /app/storage /app/bootstrap/cache
chmod -R 775 /app/storage /app/bootstrap/cache

if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    php artisan migrate --force
fi

php artisan storage:link --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

exec "$@"
EOF
RUN chmod +x /usr/local/bin/docker-entrypoint

RUN mkdir -p /etc/supervisor/conf.d && cat > /etc/supervisor/conf.d/app.conf <<'EOF'
[supervisord]
nodaemon=true
user=root
logfile=/dev/null
logfile_maxbytes=0
pidfile=/run/supervisord.pid

[program:frankenphp]
command=frankenphp run --config /etc/frankenphp/Caddyfile
autostart=true
autorestart=true
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0
stopsignal=SIGTERM
stopwaitsecs=30

[program:scheduler]
command=php /app/artisan schedule:work
autostart=true
autorestart=true
user=www-data
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0

[program:queue]
command=php /app/artisan queue:work --sleep=3 --tries=3 --timeout=60 --max-time=3600
autostart=true
autorestart=true
user=www-data
stopwaitsecs=3600
stopsignal=SIGTERM
stdout_logfile=/dev/stdout
stdout_logfile_maxbytes=0
stderr_logfile=/dev/stderr
stderr_logfile_maxbytes=0
EOF

COPY --from=vendor /app/vendor ./vendor
COPY --from=frontend /app/public/build ./public/build
COPY . .

RUN chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

# The release this image was built from (e.g. 3.12.0, or main-<sha>), shown
# in the web app's footer and to the CLI. Set late so it doesn't bust the
# layer cache.
ARG ENVAULT_VERSION=dev
ENV ENVAULT_VERSION=${ENVAULT_VERSION}

EXPOSE 80 443 443/udp

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s \
    CMD wget -qO- http://localhost/up || exit 1

ENTRYPOINT ["docker-entrypoint"]
CMD ["supervisord", "-c", "/etc/supervisor/conf.d/app.conf", "-n"]
