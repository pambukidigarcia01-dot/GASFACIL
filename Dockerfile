FROM php:8.2-apache

RUN docker-php-ext-install pdo pdo_mysql \
    && a2enmod rewrite headers \
    && sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf

RUN { echo 'upload_max_filesize=8M'; echo 'post_max_size=10M'; } > /usr/local/etc/php/conf.d/uploads.ini \
    && printf '<Directory /var/www/html/storage>\n    Require all denied\n</Directory>\n' > /etc/apache2/conf-available/deny-storage.conf \
    && a2enconf deny-storage

COPY . /var/www/html/
RUN mkdir -p /var/www/html/storage/proofs && chown -R www-data:www-data /var/www/html

EXPOSE 80
