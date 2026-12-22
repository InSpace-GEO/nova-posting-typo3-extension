<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use InSpace\NovaPublishing\Connection\Connection;
use InSpace\NovaPublishing\Security\BackendAccess;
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
        // Checked again on every delivery: the user may have been made an admin or system maintainer since it was chosen.
        if ($user->isAdmin() || in_array((int)$user->user['uid'], BackendAccess::systemMaintainers(), true)) {
            throw new NativeWriteFailed('actor', 'The posting user is an admin or system maintainer. Choose a normal backend user on the NOVA connection screen.');
        }
        $user->fetchGroupData();
        return $user;
    }
}
