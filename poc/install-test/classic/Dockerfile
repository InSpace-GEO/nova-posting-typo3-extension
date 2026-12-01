# Fresh classic-mode (non-Composer) TYPO3 13.4 site with EXT:news from the TER.
# The NOVA extension is NOT included: the test uploads the release ZIP in the Extension Manager.
FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        unzip curl libicu-dev libzip-dev libpng-dev libjpeg-dev libfreetype6-dev graphicsmagick \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" intl zip gd mysqli pdo_mysql opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*
RUN { echo 'memory_limit=512M'; echo 'max_execution_time=240'; echo 'upload_max_filesize=32M'; echo 'post_max_size=32M'; } \
      > /usr/local/etc/php/conf.d/typo3.ini \
    && printf '<Directory /var/www/html>\n  AllowOverride All\n</Directory>\n' > /etc/apache2/conf-enabled/typo3.conf

ARG TYPO3_VERSION=13.4.40
ARG TYPO3_SHA256=9b51a23252d4e9ab6820902c5d2ba991837ae609cf41b341b838662ac655bfe3
ARG NEWS_VERSION=12.3.2
RUN curl -fsSL -o /tmp/typo3.tgz "https://cdn.typo3.com/typo3/${TYPO3_VERSION}/typo3_src-${TYPO3_VERSION}.tar.gz" \
    && echo "${TYPO3_SHA256}  /tmp/typo3.tgz" | sha256sum -c - \
    && tar -xzf /tmp/typo3.tgz -C /usr/src && rm /tmp/typo3.tgz \
    && cd /var/www/html \
    && ln -s /usr/src/typo3_src-${TYPO3_VERSION} typo3_src \
    && ln -s typo3_src/typo3 typo3 && ln -s typo3_src/index.php index.php \
    && cp typo3_src/vendor/typo3/cms-install/Resources/Private/FolderStructureTemplateFiles/root-htaccess .htaccess 2>/dev/null || cp /usr/src/typo3_src-${TYPO3_VERSION}/typo3/sysext/install/Resources/Private/FolderStructureTemplateFiles/root-htaccess .htaccess \
    && mkdir -p typo3conf/ext/news \
    && curl -fsSL -o /tmp/news.zip "https://extensions.typo3.org/extension/download/news/${NEWS_VERSION}/zip/" \
    && unzip -q /tmp/news.zip -d typo3conf/ext/news && rm /tmp/news.zip

# Demo content + restricted posting user (test fixture only; needs nova_publishing to be uploaded first).
COPY poc/site /var/www/html/typo3conf/ext/nova_poc_site
RUN printf '%s\n' "<?php" "\$EM_CONF[\$_EXTKEY] = ['title' => 'NOVA demo site', 'version' => '0.0.1', 'state' => 'test'," \
      "  'autoload' => ['psr-4' => ['InSpace\\\\NovaPocSite\\\\' => 'Classes/']]," \
      "  'constraints' => ['depends' => ['typo3' => '13.4.0-14.99.99', 'news' => '', 'nova_publishing' => '']]];" \
      > /var/www/html/typo3conf/ext/nova_poc_site/ext_emconf.php \
    && rm -f /var/www/html/typo3conf/ext/nova_poc_site/composer.json \
    && chown -R www-data:www-data /var/www/html

COPY poc/install-test/classic/entrypoint.sh /usr/local/bin/classic-entrypoint
RUN chmod +x /usr/local/bin/classic-entrypoint
ENTRYPOINT ["classic-entrypoint"]
CMD ["apache2-foreground"]
