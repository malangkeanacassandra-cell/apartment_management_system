# AMCK Compound backend for Render (Docker). The frontend is deployed separately on Vercel.
FROM php:8.2-apache

RUN docker-php-ext-install pdo_mysql \
 && a2enmod rewrite headers \
 && echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf \
 && a2enconf servername

# Serve the backend/ folder as the web root: /api/*.php, /jobs/run.php
ENV APACHE_DOCUMENT_ROOT=/var/www/html/backend
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
 && printf '<Directory /var/www/html/backend>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/amck.conf \
 && a2enconf amck

# Picture uploads (T7) and quiet, JSON-safe PHP errors
RUN printf 'upload_max_filesize=5M\npost_max_size=8M\nmemory_limit=128M\ndisplay_errors=Off\nlog_errors=On\nerror_log=/dev/stderr\n' > /usr/local/etc/php/conf.d/amck.ini

COPY backend /var/www/html/backend
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh && chown -R www-data:www-data /var/www/html

EXPOSE 10000
CMD ["docker-entrypoint.sh"]
