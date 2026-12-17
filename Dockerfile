FROM php:8.3-apache
RUN apt-get update \
 && apt-get install -y --no-install-recommends libonig-dev libzip-dev libpq-dev \
 && docker-php-ext-install pdo_pgsql mbstring zip \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod headers expires
ENV APACHE_DOCUMENT_ROOT=/var/www/html
WORKDIR /var/www/html
COPY docker/php-cga.ini /usr/local/etc/php/conf.d/cga.ini
COPY index.html.html /var/www/html/index.html
COPY api/ /var/www/html/api/
COPY tools/ /var/www/html/tools/
RUN chown -R www-data:www-data /var/www/html \
 && printf '%s\n' 'Options -Indexes' 'Header always set X-Frame-Options "DENY"' 'Header always set Permissions-Policy "camera=(), microphone=(), geolocation=()"' > /var/www/html/.htaccess
EXPOSE 80
