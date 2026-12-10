FROM node:22-alpine AS frontend
WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY resources ./resources
COPY public ./public
COPY tsconfig.json vite.config.ts tailwind.config.js postcss.config.js ./
RUN npm run build

FROM php:8.3-cli-bookworm
WORKDIR /var/www/html

RUN apt-get update && apt-get install -y --no-install-recommends \
    curl git unzip libicu-dev libzip-dev libxml2-dev libsqlite3-dev libpq-dev libonig-dev \
    && docker-php-ext-install pdo_mysql pdo_pgsql pdo_sqlite mbstring intl zip xml dom bcmath pcntl opcache \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-scripts --optimize-autoloader

COPY . .
COPY --from=frontend /app/public/build ./public/build

RUN chmod +x /var/www/html/docker/entrypoint.sh \
    && mkdir -p \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
        database \
    && php artisan package:discover --ansi

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS "http://127.0.0.1:${PORT:-8080}/api/v1/health" || exit 1

ENTRYPOINT ["/var/www/html/docker/entrypoint.sh"]
