FROM php:8.3-apache-bookworm

RUN apt-get update \
    && apt-get install --no-install-recommends -y libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && a2enmod headers \
    && rm -rf /var/lib/apt/lists/*

RUN sed -ri -e 's!/var/www/html!/var/www/html/web!g' \
        /etc/apache2/sites-available/*.conf \
        /etc/apache2/apache2.conf \
        /etc/apache2/conf-available/*.conf \
    && printf '%s\n' \
      '<Directory /var/www/html/web/area-cameras/runtime>' \
      '    Require all denied' \
      '</Directory>' \
      '<Directory /var/www/html/web/zone-board>' \
      '    AllowOverride All' \
      '</Directory>' \
      > /etc/apache2/conf-available/crowd-level-web.conf \
    && a2enconf crowd-level-web

COPY docker/web/entrypoint.sh /usr/local/bin/crowd-web-entrypoint
RUN chmod 755 /usr/local/bin/crowd-web-entrypoint

ENTRYPOINT ["/usr/local/bin/crowd-web-entrypoint"]
CMD ["apache2-foreground"]

WORKDIR /var/www/html
