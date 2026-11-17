# LF Seguros — Hetzner/Coolify deployment image.
#
# Mirrors the Bluehost shared-host environment so anything that runs here will
# run on prod: PHP 8.2.31, the cPanel extension set, ghostscript present,
# pdftotext / wkhtmltopdf intentionally absent. The committed public/build/
# Vite output is trusted (the team builds locally and commits per deploy.sh),
# so no Node build stage is needed.

# Vite assets are built INSIDE the image — the committed public/build is no
# longer the source of truth (it can be removed from the repo once this has
# baked). VITE_* values arrive as build args from docker-compose.yml.
FROM node:20-alpine AS assets
WORKDIR /app
ARG VITE_APP_NAME
ARG VITE_SENTRY_DSN
ARG VITE_SENTRY_ENVIRONMENT
ARG VITE_SENTRY_TRACES_SAMPLE_RATE
ENV VITE_APP_NAME=$VITE_APP_NAME \
    VITE_SENTRY_DSN=$VITE_SENTRY_DSN \
    VITE_SENTRY_ENVIRONMENT=$VITE_SENTRY_ENVIRONMENT \
    VITE_SENTRY_TRACES_SAMPLE_RATE=$VITE_SENTRY_TRACES_SAMPLE_RATE
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
# design-tokens.js: o tailwind.config.js importa as cores dele (LF-100710).
COPY vite.config.js tailwind.config.js design-tokens.js postcss.config.js jsconfig.json components.json ./
COPY resources/ ./resources/
# The Vite bundle (Mida avatar, FileSaver, charts) exceeds Node's default
# ~2 GB old-space ceiling inside the build container — without this the prod
# image build OOMs at Mark-Compact (seen 18/09). The build hosts have 8 GB.
ENV NODE_OPTIONS=--max-old-space-size=4096
RUN npm run build

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
COPY database/ ./database/
COPY artisan ./
# --ignore-platform-reqs because the composer:2 image bundles a newer PHP than
# our final stage (8.5 vs 8.2) and ships without gd/intl/zip/soap. We only need
# composer to lay out vendor/ here; the final stage's PHP 8.2 + installed
# extensions are what actually run the app.
RUN composer install \
    --no-dev \
    --no-scripts \
    --no-autoloader \
    --no-interaction \
    --prefer-dist \
    --ignore-platform-reqs


FROM php:8.2-apache

# System packages: ghostscript for PdfCompressionService, imagick deps for
# the Imagick PECL extension, plus the libs needed by gd/intl/zip/gmp.
# poppler-utils (pdftotext) is included for the DEV/Coolify image: it powers the
# commission_source=pdf path (RVS Extrato PDF parser). Prod runs on Bluehost (not
# this image) with commission_source=xls, so it never needs pdftotext — the PDF
# path fail-fasts there if ever invoked. Still excluded: wkhtmltopdf, libreoffice.
# tesseract-ocr + tesseract-ocr-por (LF-100447): local OCR of FINE PDFs whose text
# layer is unreadable (Type 3 fonts, scans) — ~25 MB installed, tesseract-ocr pulls
# the eng/osd data as hard dependencies. Without them FineOcr fails and the pages
# are read as images instead (slower), so a missing binary degrades, never breaks.
RUN apt-get update && apt-get install -y --no-install-recommends \
        ghostscript \
        poppler-utils \
        tesseract-ocr \
        tesseract-ocr-por \
        libicu-dev \
        libzip-dev \
        libgmp-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libwebp-dev \
        libonig-dev \
        libxml2-dev \
        libmagickwand-dev \
        unzip \
        git \
        default-mysql-client \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        gd \
        intl \
        zip \
        pdo_mysql \
        gmp \
        exif \
        opcache \
        soap \
    && pecl install imagick \
    && docker-php-ext-enable imagick \
    && rm -rf /var/lib/apt/lists/*

# Composer binary (used by entrypoint for dump-autoload if ever needed).
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Apache: DocumentRoot → /var/www/html/public, enable rewrite + headers.
# Also honor X-Forwarded-Proto from Traefik so the repo's public/.htaccess
# "Force HTTPS" rule sees HTTPS=on (otherwise it 301-loops via Traefik).
RUN sed -ri -e 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/html!/var/www/html/public!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && a2enmod rewrite headers expires remoteip \
    && printf 'SetEnvIf X-Forwarded-Proto https HTTPS=on\nRemoteIPHeader X-Forwarded-For\nRemoteIPInternalProxy 10.0.0.0/8\nRemoteIPInternalProxy 172.16.0.0/12\n' \
       > /etc/apache2/conf-available/zz-forward-proto.conf \
    && a2enconf zz-forward-proto \
    # Apache >= 2.4.54 defaults LimitRequestBody to 1 GiB — the app accepts
    # uploads up to 2 GB, so raise the cap explicitly (2.2 GB headroom).
    && printf 'LimitRequestBody 2306867200\n' > /etc/apache2/conf-available/zz-body-limit.conf \
    && a2enconf zz-body-limit

# Activate PHP's production ini: the official image ships with NO php.ini,
# so compiled defaults apply — display_errors=1 (raw errors printed to the
# browser) and log_errors=0 (and never logged). php.ini-production flips
# both the right way; everything below still overrides it via conf.d.
RUN mv /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini

# PHP runtime tuning to match Bluehost test env php.ini.
RUN { \
        echo 'memory_limit=512M'; \
        echo 'upload_max_filesize=2048M'; \
        echo 'post_max_size=2100M'; \
        echo 'max_input_time=3600'; \
        echo 'max_execution_time=0'; \
        echo 'date.timezone=Europe/Lisbon'; \
        echo 'expose_php=Off'; \
        echo 'opcache.enable=1'; \
        echo 'opcache.memory_consumption=192'; \
        echo 'opcache.max_accelerated_files=20000'; \
        echo 'opcache.validate_timestamps=1'; \
        echo 'opcache.revalidate_freq=2'; \
    } > /usr/local/etc/php/conf.d/zz-app.ini

# Ghostscript on Debian lives at /usr/bin/gs. Debian's merged-usr layout makes
# /bin a symlink to /usr/bin, so /bin/gs already resolves to the same binary —
# no extra symlink needed.

WORKDIR /var/www/html

# App code first, then vendored deps and final autoload optimization.
COPY --chown=www-data:www-data . /var/www/html
COPY --from=vendor --chown=www-data:www-data /app/vendor /var/www/html/vendor
# In-image Vite build wins over whatever public/build the repo carries.
COPY --from=assets --chown=www-data:www-data /app/public/build /var/www/html/public/build

# Patch public/.htaccess force-HTTPS rule to also check X-Forwarded-Proto.
# %{HTTPS} is only set by mod_ssl on direct SSL connections; behind Traefik
# the connection to Apache is plain HTTP, so the rule would 301-loop. Adding
# the proxy header check makes the rule a no-op when the edge already
# terminated TLS.
RUN sed -i '/^[[:space:]]*RewriteCond %{HTTPS} off/a\    RewriteCond %{HTTP:X-Forwarded-Proto} !=https' /var/www/html/public/.htaccess

RUN composer dump-autoload --optimize --no-dev --no-interaction \
    && mkdir -p storage/framework/sessions storage/framework/views storage/framework/cache storage/framework/testing \
        storage/logs storage/app/public storage/app/private storage/app/temp bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
# LF-100592: the scheduler runs under this wrapper (graceful stop on SIGTERM).
COPY docker/scheduler-graceful.sh /usr/local/bin/scheduler-graceful.sh
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/scheduler-graceful.sh

EXPOSE 80
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["apache2-foreground"]
