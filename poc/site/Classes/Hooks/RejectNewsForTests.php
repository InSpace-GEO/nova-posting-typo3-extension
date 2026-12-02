<?php

declare(strict_types=1);

namespace InSpace\NovaPocSite\Hooks;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;

/**
 * Test switch: behaves like another extension that refuses news saves, so the
 * "TYPO3 refused the item" path can be tested. Off unless a flag file exists:
 *   var/nova-poc-reject-news  → refuses politely (logs a reason, saves nothing)
 *   var/nova-poc-throw-news   → crashes the save with an exception
 */
final class RejectNewsForTests
{
    public function processDatamap_preProcessFieldArray(array &$fieldArray, string $table, string|int $id, DataHandler $dataHandler): void
    {
        if ($table !== 'tx_news_domain_model_news' || !str_starts_with((string)$id, 'NEW')) {
            return;
        }
        if (is_file(Environment::getVarPath() . '/nova-poc-throw-news')) {
            throw new \RuntimeException('Example extension crashed: news import is locked.');
        }
        if (is_file(Environment::getVarPath() . '/nova-poc-reject-news')) {
            $dataHandler->log($table, 0, 1, null, SystemLogErrorClassification::USER_ERROR, 'Example extension: every news article needs a reviewer before it can be saved.');
            $fieldArray = [];
        }
    }
}
