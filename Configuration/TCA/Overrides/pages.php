<?php

declare(strict_types=1);

defined('TYPO3') or die();

// Operation marker: lets the writer find a page it created before a crash or lost receipt,
// so recovery never creates a second native item. Not editable, not shown in forms.
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addTCAcolumns('pages', [
    'tx_novapublishing_operation' => [
        'config' => ['type' => 'passthrough'],
    ],
]);
