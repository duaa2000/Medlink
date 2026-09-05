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

# npm المرفق مع node:20-alpine (10.8.x) مصاب بعلة الاعتماديات الاختيارية
# (npm/cli#4828): يختار ارتباط rolldown الأصلي حسب المعمارية فقط ويتجاهل
# libc، فيثبّت binding-linux-x64-gnu على alpine (musl) ثم يفشل
# `vite build` بـ "Cannot find native binding". npm 11 يحترم libc
# ويثبّت binding-linux-x64-musl الموجود أصلاً في package-lock.json.
RUN npm i -g npm@11
RUN npm ci
COPY backend/ ./

# سمة Filament (resources/css/filament/admin/theme.css) تستورد
# vendor/filament/filament/resources/css/index.css، فلا يمكن لـ Vite أن
# يبني بدون vendor. تُؤخذ من مرحلة composer لا من المضيف حتى يطابق
# الناتج composer.lock بدل ما يصادف وجوده على جهاز المطوّر.
# vendor/filament وحده لا vendor كاملاً: هذه المرحلة لا تحتاج غيره — لا @import
# ولا @source في theme.css يشير خارج filament/. ونسخ vendor الكامل هنا
# يعني 16425 ملفاً بدل 5002 — أي أكثر من 11 ألف inode إضافي بلا
# مقابل. حصّة المشروع (prjquota) على سيرفر النشر تنفد من الـ inodes
# قبل أن تنفد من المساحة، وهذا الفرق وحده كان يُفشل البناء
# بـ "disk quota exceeded".
COPY --from=vendor /app/vendor/filament ./vendor/filament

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
