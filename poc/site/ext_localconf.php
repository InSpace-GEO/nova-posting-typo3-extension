<?php

defined('TYPO3') or die();

// Test switch only (see the class): simulates another extension that refuses news saves.
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['nova_poc_site']
    = \InSpace\NovaPocSite\Hooks\RejectNewsForTests::class;
