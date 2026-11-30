# syntax=docker/dockerfile:1
#
# The CRMS application image. docker-compose.yml starts it three times with a
# different command each: the website (PHP-FPM, behind nginx), the queue worker
# that outlines and reads aligned pages (php artisan queue:work), and the
# scheduler that deletes unsubmitted pages (php artisan schedule:work).
#
# It holds Kraken as well as PHP because the queue worker runs
# ml/line_markers.py as a child process (app/Services/Lines/LineMarkers.php),
# so both have to live in the same container.
#
# Built in stages: Node builds the CSS and JavaScript, then only the built
# files are copied into the PHP image, which has no Node in it. Its last two
# stages are the two images it can become:
#
#   app   what docker-compose.yml runs: no development packages, no Composer,
#         and every process runs as the unprivileged user crms, never root.
#   test  app plus the development packages, to run the tests inside Docker
#         (docker compose run --rm test).
#   nginx the web server in front of the website: only public/ (the built CSS,
#         JavaScript and images) and its settings, no PHP and no code.

# ---------------------------------------------------------------------------
# Stage 1: front-end files (npm run build)
# ---------------------------------------------------------------------------
FROM node:22-bookworm-slim AS assets

WORKDIR /src

# The package lists first, on their own: Docker reuses this step's result on
# the next build as long as they are unchanged, so npm ci only reruns when a
# package changes, not on every code edit.
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

# Then the code. Tailwind reads the Blade views and scripts to decide which
# CSS classes to keep, so it needs the whole project, not just resources/.
COPY . .
RUN npm run build

# ---------------------------------------------------------------------------
# Stage 2: the image that runs
# ---------------------------------------------------------------------------
# Debian 12 ("bookworm") with Python 3.13, the version both Windows Python
# environments use. Debian 12's own PHP is 8.2, the same as XAMPP's 8.2.12.
FROM python:3.13-slim-bookworm AS build

# PHP and the extensions Laravel uses. pdo_mysql comes from php8.2-mysql;
# pcntl, which lets queue:work enforce --timeout, is built into php8.2-cli.
# gd is for the tests: UploadedFile::fake()->image() draws its images with it.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        php8.2-cli \
        php8.2-fpm \
        php8.2-mysql \
        php8.2-mbstring \
        php8.2-xml \
        php8.2-curl \
        php8.2-zip \
        php8.2-intl \
        php8.2-bcmath \
        php8.2-gd \
        php8.2-opcache \
        php8.2-readline \
        unzip \
    && rm -rf /var/lib/apt/lists/*

# Upload limits as on Windows, plus production settings (php.ini explains each).
COPY docker/app/php.ini /etc/php/8.2/cli/conf.d/99-crms.ini
COPY docker/app/php.ini /etc/php/8.2/fpm/conf.d/99-crms.ini
# The website's PHP processes (docker-compose.yml: web). The package's own pool
# and service files are for a root-run system service; this image never uses them.
COPY docker/app/php-fpm.conf /etc/php/8.2/fpm/php-fpm-crms.conf

# The user every process runs as. Its number matches the usual first account on
# a Linux computer (1000), so the scans it writes into docker-data/ belong to
# that account there too. Another number: docker compose build --build-arg APP_UID=...
ARG APP_UID=1000
RUN groupadd --gid ${APP_UID} crms \
    && useradd --uid ${APP_UID} --gid crms --create-home --shell /usr/sbin/nologin crms

# Kraken in its own virtual environment, like ml/.venv-kraken on Windows: it
# needs torch 2.14, while the OCR service (its own image) keeps torch 2.6.
# CPU builds of torch: Docker cannot use an Apple GPU, and a Mac has no NVIDIA
# card. Retries because large downloads from PyTorch's index sometimes reset.
ENV PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    PIP_DEFAULT_TIMEOUT=120 \
    PIP_RETRIES=10
COPY docker/app/requirements-kraken.txt /tmp/requirements-kraken.txt
RUN python -m venv /opt/kraken \
    && /opt/kraken/bin/pip install torch==2.14.0 torchvision==0.29.0 \
        --index-url https://download.pytorch.org/whl/cpu \
    && /opt/kraken/bin/pip install -r /tmp/requirements-kraken.txt \
    && /opt/kraken/bin/python -c "import kraken, torch; print('kraken ready, torch', torch.__version__)"

# Laravel finds Kraken here (config/services.php reads LINE_MARKERS_PYTHON).
# "cpu" because this image has no GPU build of torch to try.
ENV LINE_MARKERS_PYTHON=/opt/kraken/bin/python \
    LINE_MARKERS_DEVICE=cpu

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Composer packages, before the code for the same reason as npm ci above.
# Production packages only: test tools (PHPUnit, Faker, ...) are not in the
# image the website runs, only in the test image below.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist \
        --no-scripts --no-autoloader

COPY . .
# Snap to table starts Python afresh for every page. crms cannot write here, so
# without this the scripts would be compiled again each time.
RUN /opt/kraken/bin/python -m compileall -q ml/*.py
COPY --from=assets /src/public/build public/build
COPY --from=assets /src/public/vendor/pdfjs public/vendor/pdfjs

# .dockerignore keeps storage/ out of the image, so its folders are made here.
# docker-compose.yml then shares storage/app and storage/logs with this
# computer, so scans and logs outlive the container.
#
# The code belongs to root and crms can only read it, so nothing that runs in
# the container can change it. crms may write only where Laravel must:
# storage/ and bootstrap/cache/.
RUN mkdir -p storage/app/private storage/app/public \
        storage/framework/cache/data storage/framework/sessions \
        storage/framework/testing storage/framework/views \
        storage/logs bootstrap/cache \
    && composer dump-autoload --optimize --no-dev --no-interaction \
    && chown -R crms:crms storage bootstrap/cache \
    && chmod -R u=rwX,g=rX,o= storage bootstrap/cache

# ---------------------------------------------------------------------------
# test: the development packages added, for docker compose run --rm test
# ---------------------------------------------------------------------------
FROM build AS test
RUN composer install --no-interaction --no-progress --prefer-dist --no-scripts \
    && composer dump-autoload --optimize --no-interaction \
    && chown -R crms:crms storage bootstrap/cache
ENV HOME=/home/crms
USER crms
CMD ["php", "artisan", "test"]

# ---------------------------------------------------------------------------
# nginx: the web server (docker-compose.yml: nginx). It runs as an ordinary
# user (nginx-unprivileged) on a read-only file system, and holds only public/:
# no PHP, no code, no settings of CRMS's.
# ---------------------------------------------------------------------------
FROM nginxinc/nginx-unprivileged:1.29-alpine AS nginx
COPY --from=build /var/www/html/public /var/www/html/public
COPY docker/nginx/crms.conf /etc/nginx/crms/crms.conf
COPY docker/nginx/lan.conf /etc/nginx/crms/lan.conf
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf

# ---------------------------------------------------------------------------
# app: what docker-compose.yml runs. Last, so a plain build makes this one.
# ---------------------------------------------------------------------------
FROM build AS app

# Composer only installs packages; the running image has no use for it.
RUN rm -f /usr/bin/composer

# Kraken's and torch's caches go to crms's own home, not to root's.
ENV HOME=/home/crms

USER crms

# The website: PHP-FPM, behind nginx (docker-compose.yml). The worker and the
# scheduler run other commands with this same image.
EXPOSE 9000
CMD ["php-fpm8.2", "--nodaemonize", "--fpm-config", "/etc/php/8.2/fpm/php-fpm-crms.conf"]
