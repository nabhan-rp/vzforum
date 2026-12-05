# syntax=docker/dockerfile:1

# Flarum v2.0.2 on PHP 8.5 + FrankenPHP (single lightweight binary, fast cold start)
FROM dunglas/frankenphp:1-php8.5-alpine AS base

# Install PHP extensions required by Flarum v2.0.2 core & bundled extensions
RUN install-php-extensions \
    gd \
    intl \
    zip \
    exif \
    fileinfo \
    pdo_sqlite \
    pdo_mysql \
    pdo_pgsql \
    opcache

# Tune PHP for low-memory serverless containers (lite 256MiB / basic 1GiB)
RUN { \
    echo 'memory_limit=128M'; \
    echo 'upload_max_filesize=20M'; \
    echo 'post_max_size=24M'; \
    echo 'max_execution_time=120'; \
    echo 'expose_php=Off'; \
    echo 'display_errors=Off'; \
    echo 'log_errors=On'; \
    echo 'error_log=/dev/stderr'; \
    echo 'opcache.enable=1'; \
    echo 'opcache.memory_consumption=32'; \
    echo 'opcache.interned_strings_buffer=8'; \
    echo 'opcache.max_accelerated_files=16000'; \
    echo 'opcache.validate_timestamps=0'; \
    echo 'opcache.save_comments=1'; \
    } > /usr/local/etc/php/conf.d/99-flarum-serverless.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Copy Flarum serverless skeleton and install official Flarum v2.0.2 packages
COPY flarum/composer.json ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader

# Copy Flarum serverless PHP bridge & entrypoints, then build authoritative classmap including src/
COPY flarum/ ./
RUN composer dump-autoload \
    --no-dev \
    --optimize \
    --classmap-authoritative
COPY Caddyfile /etc/caddy/Caddyfile

# Prepare writable scratch storage directories
RUN mkdir -p /app/public/assets/avatars /app/storage/cache /app/storage/formatter \
    /app/storage/less /app/storage/locale /app/storage/logs /app/storage/sessions \
    /app/storage/tmp /app/storage/views /tmp/flarum-storage \
    && chmod -R 0775 /app/public/assets /app/storage /tmp/flarum-storage \
    && rm -f /usr/bin/composer

ENV SERVER_NAME=:8080
ENV CF_BINDINGS_MODE=gateway
ENV CF_BINDINGS_GATEWAY_URL=http://cf-bindings.internal

EXPOSE 8080

CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
