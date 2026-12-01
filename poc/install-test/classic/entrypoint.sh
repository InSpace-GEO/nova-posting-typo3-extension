#!/usr/bin/env bash
# First start: install classic TYPO3 with EXT:news. A background loop stands in for the
# Scheduler cron and runs the NOVA delivery command once the extension has been uploaded.
set -euo pipefail
cd /var/www/html
T3=typo3/sysext/core/bin/typo3
if [ ! -f typo3conf/system/settings.php ]; then
    echo "[classic] installing TYPO3…"
    until php -r 'exit(@mysqli_connect("c13-db","typo3","typo3","typo3") ? 0 : 1);'; do sleep 2; done
    su -s /bin/bash www-data -c "$T3 setup --no-interaction --force --driver=mysqli \
        --host=c13-db --port=3306 --dbname=typo3 --username=typo3 --password=typo3 \
        --admin-username=admin --admin-user-password='Nova-Poc-2026!' --admin-email=admin@example.test \
        --project-name='NOVA classic test' --server-type=apache --create-site='${SITE_BASE}'"
    cat > typo3conf/system/additional.php <<'PHP'
<?php
$GLOBALS['TYPO3_CONF_VARS']['SYS']['trustedHostsPattern'] = '.*';
$GLOBALS['TYPO3_CONF_VARS']['SYS']['displayErrors'] = 1;
$GLOBALS['TYPO3_CONF_VARS']['SYS']['devIPmask'] = '*';
PHP
    chown www-data:www-data typo3conf/system/additional.php
    su -s /bin/bash www-data -c "$T3 extension:activate news && $T3 extension:setup"
    echo "[classic] ready: ${SITE_BASE}typo3  (admin / Nova-Poc-2026!)"
fi
(
    while true; do
        if [ -f typo3conf/ext/nova_publishing/ext_emconf.php ]; then
            su -s /bin/bash www-data -c "$T3 nova:deliveries:run" >/dev/null 2>&1 || true
        fi
        sleep 5
    done
) &
exec docker-php-entrypoint "$@"
