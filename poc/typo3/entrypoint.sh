#!/usr/bin/env bash
# First start: install TYPO3 (SQLite), set up extensions, seed the PoC site and the NOVA connection.
set -euo pipefail
cd /var/www/project

if [ ! -f config/system/settings.php ]; then
    echo "[poc] installing TYPO3…"
    vendor/bin/typo3 setup --no-interaction --force \
        --driver=sqlite \
        --admin-username=admin --admin-user-password='Nova-Poc-2026!' --admin-email=admin@example.test \
        --project-name='NOVA TYPO3 PoC' --server-type=apache --create-site='http://localhost:8080/'
    cat > config/system/additional.php <<'PHP'
<?php
// Local PoC only: lenient host check (fake NOVA calls http://typo3/…) and visible errors.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['trustedHostsPattern'] = '.*';
$GLOBALS['TYPO3_CONF_VARS']['SYS']['displayErrors'] = 1;
$GLOBALS['TYPO3_CONF_VARS']['SYS']['devIPmask'] = '*';
$GLOBALS['TYPO3_CONF_VARS']['BE']['debug'] = true;
$GLOBALS['TYPO3_CONF_VARS']['FE']['debug'] = false;
PHP
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 nova:poc:seed
    chown -R www-data:www-data var public/fileadmin public/typo3temp config
    echo "[poc] ready: http://localhost:8080/typo3  (admin / Nova-Poc-2026!)"
else
    # Pick up schema changes from the live-mounted extension.
    vendor/bin/typo3 extension:setup >/dev/null || true
    chown -R www-data:www-data var public/fileadmin public/typo3temp config
fi

exec docker-php-entrypoint "$@"
