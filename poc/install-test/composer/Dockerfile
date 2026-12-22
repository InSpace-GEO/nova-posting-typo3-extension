# Fresh TYPO3 14 project: the NOVA extension comes from Packagist (no local source).
# Build context is the repository root (see poc/install-test/docker-compose.yml).
FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libicu-dev libzip-dev libpng-dev libjpeg-dev libfreetype6-dev libsqlite3-dev graphicsmagick \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" intl zip gd pdo_sqlite opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN { echo 'memory_limit=512M'; echo 'max_execution_time=240'; echo 'upload_max_filesize=32M'; echo 'post_max_size=32M'; } \
      > /usr/local/etc/php/conf.d/typo3.ini
ENV APACHE_DOCUMENT_ROOT=/var/www/project/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf \
    && printf '<Directory /var/www/project/public>\n  AllowOverride All\n  Require all granted\n</Directory>\n' > /etc/apache2/conf-enabled/typo3.conf

# NOVA_SOURCE=packagist (default): the published release, exactly what a client gets.
# NOVA_SOURCE=local: the working copy's shipped files as a release candidate (0.1.99), to test fixes.
ARG NOVA_SOURCE=packagist
COPY Classes /ext-src/Classes
COPY Configuration /ext-src/Configuration
COPY Resources /ext-src/Resources
COPY composer.json ext_emconf.php ext_tables.sql ext_conf_template.txt LICENSE.txt /ext-src/
COPY poc/site /poc-site
COPY poc/install-test/composer/composer.json /var/www/project/composer.json
WORKDIR /var/www/project
RUN if [ "$NOVA_SOURCE" = local ]; then \
        composer config repositories.ext '{"type":"path","url":"/ext-src","options":{"symlink":false,"versions":{"inspace/nova-typo3":"0.1.99"}}}'; \
    fi \
    && composer install --no-interaction --no-progress --prefer-dist && composer show inspace/nova-typo3 | head -6

COPY poc/install-test/composer/entrypoint.sh /usr/local/bin/install-test-entrypoint
RUN chmod +x /usr/local/bin/install-test-entrypoint
ENTRYPOINT ["install-test-entrypoint"]
CMD ["apache2-foreground"]
