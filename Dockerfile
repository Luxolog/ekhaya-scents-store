FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev libpq-dev \
    && docker-php-ext-install pdo_pgsql curl \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Only public/ becomes Apache's document root; private server code and SQL stay outside it.
WORKDIR /var/www/html
COPY public/ /var/www/html/
COPY private/server/ /opt/ekhaya/private/server/

ENV EKHAYA_PRIVATE_ROOT=/opt/ekhaya/private/server

RUN chown -R www-data:www-data /var/www/html /opt/ekhaya/private/server \
    && printf '%s\n' \
      '<Directory /var/www/html>' \
      '  AllowOverride All' \
      '  Require all granted' \
      '</Directory>' \
      'Options -Indexes' \
      > /etc/apache2/conf-available/ekhaya-scents.conf \
    && a2enconf ekhaya-scents

# Render supplies PORT; configure both Apache's listener and virtual host at startup.
EXPOSE 10000
CMD ["sh", "-c", "PORT=${PORT:-10000}; sed -ri \"s/^Listen 80$/Listen ${PORT}/\" /etc/apache2/ports.conf; sed -ri \"s/<VirtualHost \\*:80>/<VirtualHost *:${PORT}>/\" /etc/apache2/sites-available/000-default.conf; exec apache2-foreground"]
