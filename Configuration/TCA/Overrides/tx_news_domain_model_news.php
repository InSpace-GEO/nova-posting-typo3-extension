<?php

declare(strict_types=1);

defined('TYPO3') or die();

// Operation marker on news records created by NOVA (see pages.php for the rationale).
if (isset($GLOBALS['TCA']['tx_news_domain_model_news'])) {
    \TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addTCAcolumns('tx_news_domain_model_news', [
        'tx_novapublishing_operation' => ['config' => ['type' => 'passthrough']],
    ]);
}
