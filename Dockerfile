FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev \
    && docker-php-ext-install pdo_mysql curl \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# The V2 package is expected at repository root with public/, private/, database/.
# Only public/ becomes Apache's document root; secrets and SQL stay outside it.
WORKDIR /var/www/html
COPY public/ /var/www/html/
COPY private/server/ /opt/ekhaya/private/server/

ENV EKHAYA_PRIVATE_ROOT=/opt/ekhaya/private/server

RUN chown -R www-data:www-data /var/www/html /opt/ekhaya/private/server \
    && printf '%s\\n' \
      '<Directory /var/www/html>' \
      '  AllowOverride All' \
      '  Require all granted' \
      '</Directory>' \
      'Options -Indexes' \
      > /etc/apache2/conf-available/ekhaya-scents.conf \
    && a2enconf ekhaya-scents

EXPOSE 80
