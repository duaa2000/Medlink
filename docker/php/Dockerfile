FROM php:8.3-fpm

# أدوات النظام
RUN apt-get update && apt-get install -y \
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
    gnupg \
    ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# تثبيت Node.js (مطلوب لبناء أصول Filament: Tailwind, Alpine.js)
RUN curl -fsSL https://deb.nodesource.com/setup_20.x | bash - \
    && apt-get install -y nodejs

# إضافات PHP الأساسية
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
    opcache

# Redis (عبر PECL)
RUN pecl install redis && docker-php-ext-enable redis

# تثبيت Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /var/www

RUN chown -R www-data:www-data /var/www

EXPOSE 9000

CMD ["php-fpm"]