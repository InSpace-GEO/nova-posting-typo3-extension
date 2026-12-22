# Local PoC image: TYPO3 v13 + EXT:news + the NOVA extension (path package, live-mounted).
# Build context is the repository root (see poc/docker-compose.yml).
FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libicu-dev libzip-dev libpng-dev libjpeg-dev libfreetype6-dev libsqlite3-dev graphicsmagick \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" intl zip gd pdo_sqlite opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN { echo 'memory_limit=512M'; echo 'max_execution_time=240'; echo 'max_input_vars=1500'; \
      echo 'upload_max_filesize=32M'; echo 'post_max_size=32M'; echo 'opcache.validate_timestamps=1'; echo 'opcache.revalidate_freq=0'; } \
      > /usr/local/etc/php/conf.d/typo3.ini

ENV APACHE_DOCUMENT_ROOT=/var/www/project/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf \
    && printf '<Directory /var/www/project/public>\n  AllowOverride All\n  Require all granted\n</Directory>\n' > /etc/apache2/conf-enabled/typo3.conf

# Path packages are copied for the build; compose mounts the live sources over them.
COPY composer.json /ext/composer.json
COPY Classes /ext/Classes
COPY Configuration /ext/Configuration
COPY Resources /ext/Resources
COPY ext_emconf.php ext_tables.sql ext_conf_template.txt /ext/
COPY poc/site /poc-site
COPY poc/typo3/composer.json /var/www/project/composer.json

WORKDIR /var/www/project
RUN composer install --no-interaction --no-progress --prefer-dist

COPY poc/typo3/entrypoint.sh /usr/local/bin/nova-poc-entrypoint
RUN chmod +x /usr/local/bin/nova-poc-entrypoint
ENTRYPOINT ["nova-poc-entrypoint"]
CMD ["apache2-foreground"]
