<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use InSpace\NovaPublishing\Configuration\Settings;
use InSpace\NovaPublishing\Connection\Connection;
use InSpace\NovaPublishing\Security\BackendAccess;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** The backend user DataHandler runs as, so TYPO3's own page/table permissions apply. */
final class PostingActor
{
    public static function for(Connection $connection, Settings $settings, SiteFinder $siteFinder): BackendUserAuthentication
    {
        $user = GeneralUtility::makeInstance(BackendUserAuthentication::class);
        $user->setBeUserByUid($connection->postingBackendUser);
        if (!is_array($user->user) || ($user->user['disable'] ?? 1)) {
            throw new NativeWriteFailed('actor', 'The configured posting user is missing or disabled.');
        }
        $user->fetchGroupData();
        // Checked on every delivery: the user (or the settings) may have changed since it was chosen.
        $problem = BackendAccess::postingUserProblem($user, $settings, $connection->typo3Site, $siteFinder);
        if ($problem !== '') {
            throw new NativeWriteFailed('actor', $problem);
        }
        return $user;
    }
}
