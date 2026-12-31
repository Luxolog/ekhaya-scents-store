FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev libzip-dev \
    && docker-php-ext-install pdo_mysql curl \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . /var/www/html/

# Keep the storefront public; deny access to repository and deployment files.
RUN printf '%s\\n' \
  '<Directory /var/www/html>' \
  '  AllowOverride All' \
  '  Require all granted' \
  '</Directory>' \
  'Options -Indexes' \
  > /etc/apache2/conf-available/ekhaya-scents.conf \
  && a2enconf ekhaya-scents

EXPOSE 80
