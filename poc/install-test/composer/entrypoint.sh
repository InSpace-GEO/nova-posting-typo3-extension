#!/usr/bin/env bash
# First start: install TYPO3, set up extensions, seed demo content + restricted posting user.
set -euo pipefail
cd /var/www/project
if [ ! -f config/system/settings.php ]; then
    echo "[install-test] installing TYPO3…"
    vendor/bin/typo3 setup --no-interaction --force --driver=sqlite \
        --admin-username=admin --admin-user-password='Nova-Poc-2026!' --admin-email=admin@example.test \
        --project-name='NOVA install test' --server-type=apache --create-site="${SITE_BASE}"
    cat > config/system/additional.php <<'PHP'
<?php
// Local test only: lenient host check (fake NOVA calls the container host) and visible errors.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['trustedHostsPattern'] = '.*';
$GLOBALS['TYPO3_CONF_VARS']['SYS']['displayErrors'] = 1;
$GLOBALS['TYPO3_CONF_VARS']['SYS']['devIPmask'] = '*';
PHP
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 nova:poc:seed
    chown -R www-data:www-data var public/fileadmin public/typo3temp config
    echo "[install-test] ready: ${SITE_BASE}typo3  (admin / Nova-Poc-2026!)"
else
    # Rebuilt container on kept volumes: restore what setup wrote outside them, apply schema changes.
    [ -f public/.htaccess ] || cp vendor/typo3/cms-install/Resources/Private/FolderStructureTemplateFiles/root-htaccess public/.htaccess
    vendor/bin/typo3 extension:setup >/dev/null || true
    vendor/bin/typo3 cache:flush >/dev/null || true
    mkdir -p public/typo3temp
    chown -R www-data:www-data var public/fileadmin public/typo3temp config
fi
exec docker-php-entrypoint "$@"
