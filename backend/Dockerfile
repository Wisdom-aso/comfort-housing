# Comfort Housing API — PHP 8.3 + Apache. Render injects $PORT.
FROM php:8.3-apache

RUN docker-php-ext-install pdo_mysql \
 && a2enmod rewrite headers setenvif \
 && sed -ri 's/Listen 80/Listen ${PORT}/' /etc/apache2/ports.conf \
 && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/' /etc/apache2/sites-available/000-default.conf \
 && sed -ri 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
 && { echo 'upload_max_filesize=64M'; echo 'post_max_size=72M'; echo 'memory_limit=256M'; echo 'max_execution_time=60'; echo 'expose_php=0'; } > /usr/local/etc/php/conf.d/app.ini \
 && echo 'ServerTokens Prod' >> /etc/apache2/apache2.conf

ENV PORT=10000 \
    APP_ENV=production \
    UPLOAD_DIR=/var/data/uploads

WORKDIR /var/www/html
COPY api.php .htaccess ./
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh && mkdir -p /var/data/uploads && chown -R www-data:www-data /var/data /var/www/html

EXPOSE 10000
ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]
