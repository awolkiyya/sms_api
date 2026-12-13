FROM php:8.3-fpm-bookworm

WORKDIR /var/www/html

# --------------------------------------------------
# System dependencies and PHP extensions
# --------------------------------------------------

RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    unzip \
    libpq-dev \
    libicu-dev \
    libzip-dev \
    libonig-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libxml2-dev \
    $PHPIZE_DEPS \
    && docker-php-ext-configure gd \
        --with-freetype \
        --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        mbstring \
        opcache \
        pcntl \
        pdo_pgsql \
        zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# --------------------------------------------------
# Composer
# --------------------------------------------------

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# --------------------------------------------------
# Application dependencies
# --------------------------------------------------

COPY composer.json composer.lock ./

RUN composer install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --optimize-autoloader

# --------------------------------------------------
# Application source
# --------------------------------------------------

COPY . .

# --------------------------------------------------
# Laravel directories and permissions
# --------------------------------------------------

RUN mkdir -p \
    storage/app/public \
    storage/framework/cache \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache \
    && chown -R www-data:www-data \
        storage \
        bootstrap/cache \
    && chmod -R ug+rwX \
        storage \
        bootstrap/cache

# --------------------------------------------------
# Laravel package discovery
# --------------------------------------------------

RUN composer dump-autoload \
    --no-dev \
    --optimize \
    --no-scripts \
    && php artisan package:discover --ansi

# --------------------------------------------------
# PHP production configuration
# --------------------------------------------------

COPY docker/php/production.ini \
    /usr/local/etc/php/conf.d/production.ini

COPY docker/php/entrypoint.sh \
    /usr/local/bin/laravel-entrypoint

RUN chmod +x /usr/local/bin/laravel-entrypoint

EXPOSE 9000

ENTRYPOINT ["laravel-entrypoint"]

CMD ["php-fpm"]
