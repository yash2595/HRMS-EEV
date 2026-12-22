# Build the React application for same-origin Laravel session and CSRF cookies.
FROM node:22-bookworm-slim AS frontend-build

WORKDIR /build/frontend
# Render passes service variables to Docker builds as build args. Vite embeds
# this public installer URL into the SPA at build time, so declare it in the
# frontend stage before running the production build.
ARG VITE_EEV_DESKTOP_DOWNLOAD_URL
ENV VITE_EEV_DESKTOP_DOWNLOAD_URL=$VITE_EEV_DESKTOP_DOWNLOAD_URL
# Same for the current-desktop-version outdated prompt and the optional
# realtime WebSocket URL: without these ARGs the env knobs were dead and
# only the code default in desktopReadiness.ts ever reached the bundle.
ARG VITE_EEV_DESKTOP_CURRENT_VERSION
ENV VITE_EEV_DESKTOP_CURRENT_VERSION=$VITE_EEV_DESKTOP_CURRENT_VERSION
ARG VITE_REALTIME_WS_URL
ENV VITE_REALTIME_WS_URL=$VITE_REALTIME_WS_URL
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci
COPY frontend/ ./
RUN npm run build

# Render does not provide a native PHP runtime, so run Laravel and the SPA in
# one Apache service. This keeps browser API calls and Fortify/Sanctum cookies
# on the same origin.
FROM php:8.3-apache-bookworm AS application

# Render mounts Docker secret files for group 1000; Apache reads them as www-data.
# Extensions include intl + exif so the image really mirrors the list in
# HOSTINGER-DEPLOY-NOTES.md section 1 (D12).
RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev libxml2-dev libpng-dev libjpeg-dev libzip-dev libicu-dev unzip \
    && (getent group 1000 >/dev/null || groupadd --gid 1000 render-secrets) \
    && usermod --append --groups 1000 www-data \
    && docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" bcmath exif gd intl mbstring opcache pdo_mysql xml zip \
    && a2enmod rewrite headers setenvif deflate \
    && mkdir -p /usr/local/share/eev \
    && printf 'Listen __PORT__\n' > /usr/local/share/eev/ports.conf.template \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf "opcache.enable=1\nopcache.validate_timestamps=0\nopcache.memory_consumption=128\nopcache.interned_strings_buffer=16\nopcache.max_accelerated_files=20000\n" > "$PHP_INI_DIR/conf.d/opcache-prod.ini" \
    && printf "upload_max_filesize=100M\npost_max_size=110M\nmax_execution_time=120\nmax_input_time=120\nexpose_php=Off\n" > "$PHP_INI_DIR/conf.d/uploads.ini" \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    DB_PERSISTENT=true \
    SESSION_DRIVER=database \
    SESSION_LIFETIME=480 \
    SESSION_EXPIRE_ON_CLOSE=false \
    SESSION_SECURE_COOKIE=true \
    CACHE_STORE=database \
    QUEUE_CONNECTION=database \
    EEV_DESKTOP_INSTALLER_DOWNLOAD_URL=https://drive.google.com/uc?id=1MAPsB3UDyd8gfKDw4U0vb5kwMwux_RhF&export=download \
    PORT=10000

WORKDIR /var/www/html
COPY . ./

# Keep Composer's build-time Laravel bootstrap on SQLite. Production MySQL
# credentials and CA certificates are runtime-only Render secrets.
RUN DB_CONNECTION=sqlite composer install \
        --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts \
    && mkdir -p \
        storage/app/employee-documents \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/testing \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && DB_CONNECTION=sqlite php artisan package:discover --ansi --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

COPY docker/apache-hrms.conf /usr/local/share/eev/apache.conf.template
COPY --from=frontend-build --chown=www-data:www-data /build/frontend/dist/ /var/www/html/public/
COPY docker/entrypoint.sh /usr/local/bin/eev-entrypoint
RUN chmod 0555 /usr/local/bin/eev-entrypoint

EXPOSE 10000

ENTRYPOINT ["/usr/local/bin/eev-entrypoint"]
CMD ["apache2-foreground"]
