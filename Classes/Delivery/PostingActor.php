<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use InSpace\NovaPublishing\Connection\Connection;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** The backend user DataHandler runs as, so TYPO3's own page/table permissions apply. */
final class PostingActor
{
    public static function for(Connection $connection): BackendUserAuthentication
    {
        $user = GeneralUtility::makeInstance(BackendUserAuthentication::class);
        $user->setBeUserByUid($connection->postingBackendUser);
        if (!is_array($user->user) || ($user->user['disable'] ?? 1)) {
            throw new NativeWriteFailed('actor', 'The configured posting user is missing or disabled.');
        }
        $user->fetchGroupData();
        return $user;
    }
}
