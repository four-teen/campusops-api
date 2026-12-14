FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev libonig-dev libzip-dev \
    && docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install gd mbstring mysqli zip \
    && a2enmod rewrite \
    && sed -i 's|/var/www/html|/var/www/campusops/public|g' /etc/apache2/sites-available/000-default.conf \
    && printf '%s\n' '<Directory /var/www/campusops/public>' 'AllowOverride FileInfo Indexes' 'Require all granted' '</Directory>' > /etc/apache2/conf-available/campusops.conf \
    && a2enconf campusops \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/campusops
COPY backend/ backend/
COPY bin/ bin/
COPY db/ db/
COPY management/ management/
COPY public/ public/
RUN printf 'display_errors=Off\nlog_errors=On\npost_max_size=16M\nupload_max_filesize=12M\n' > /usr/local/etc/php/conf.d/campusops.ini
