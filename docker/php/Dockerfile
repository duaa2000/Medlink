# ============================================================
# صورة مُصدَّرة (versioned) تحوي كود التطبيق داخلها.
# تُبنى وتُوسم برقم Commit عبر deploy/build-and-tag.sh — لا تُشغَّل
# بـ `build:` مباشرة في compose الإنتاج (راجع deploy/README.md).
# ============================================================

# ---------- المرحلة 1: حزم Composer ----------
FROM composer:2 AS vendor
WORKDIR /app
COPY backend/composer.json backend/composer.lock ./
RUN composer install \
    --no-dev \
    --no-scripts \
    --no-interaction \
    --prefer-dist \
    --no-autoloader\
    --ignore-platform-req=ext-intl

# ---------- المرحلة 2: أصول الواجهة (Filament: Tailwind + Alpine عبر Vite) ----------
FROM node:20-alpine AS assets
WORKDIR /app
COPY backend/package.json backend/package-lock.json ./
RUN npm ci
COPY backend/ ./
RUN npm run build

# ---------- المرحلة 3: صورة التشغيل (php-fpm) ----------
FROM php:8.3-fpm AS app

RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    curl \
    unzip \
    zip \
    libzip-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libwebp-dev \
    libicu-dev \
    libonig-dev \
    libcurl4-openssl-dev \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-install \
    pdo \
    pdo_mysql \
    mbstring \
    zip \
    exif \
    pcntl \
    gd \
    curl \
    intl \
    opcache \
    && pecl install redis && docker-php-ext-enable redis

COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /var/www

# ينسخ كود المصدر كما هو عند لحظة البناء (نفس Commit المستخدم للوسم)
COPY backend/ ./
COPY --from=vendor /app/vendor ./vendor
RUN composer dump-autoload --optimize --no-dev --no-interaction

# أصول Vite المبنية (public/build) — تُستخدم أيضاً من صورة nginx المرتبطة بنفس الوسم
COPY --from=assets /app/public/build ./public/build

RUN chown -R www-data:www-data /var/www \
    && chmod -R 775 storage bootstrap/cache

USER www-data

EXPOSE 9000

CMD ["php-fpm"]
