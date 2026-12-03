FROM php:8.3-apache-bookworm

RUN apt-get update && apt-get install -y \
    git \
    unzip \
    zip \
    libzip-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libicu-dev \
    libonig-dev \
    libxml2-dev \
    libcurl4-openssl-dev \
    libssl-dev \
    libkrb5-dev \
    libc-client2007e-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-configure imap --with-kerberos --with-imap-ssl \
    && docker-php-ext-install \
        pdo \
        pdo_mysql \
        mysqli \
        intl \
        mbstring \
        zip \
        gd \
        exif \
        imap \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

RUN pecl install redis \
    && docker-php-ext-enable redis

RUN a2enmod rewrite

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public

RUN sed -ri \
    -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
    /etc/apache2/sites-available/*.conf \
    /etc/apache2/apache2.conf \
    /etc/apache2/conf-available/*.conf

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY . .

RUN composer install --no-dev --optimize-autoloader --no-interaction

RUN mkdir -p \
    /var/www/html/storage/logs \
    /var/www/html/storage/tickets \
    /var/www/html/public/cci-attachments \
    && chown -R www-data:www-data \
    /var/www/html/storage \
    /var/www/html/public/cci-attachments

# ATLAS_PHP_LIMITS
RUN echo 'memory_limit=256M' > /usr/local/etc/php/conf.d/99-atlas-limits.ini && echo 'post_max_size=40M' >> /usr/local/etc/php/conf.d/99-atlas-limits.ini && echo 'upload_max_filesize=25M' >> /usr/local/etc/php/conf.d/99-atlas-limits.ini

EXPOSE 80

CMD ["apache2-foreground"]
