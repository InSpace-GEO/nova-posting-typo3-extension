<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Security;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

/**
 * What the signed-in backend user may see and change in the NOVA modules.
 *
 * Admins: everything. Other users (an admin granted them the NOVA modules): only TYPO3 sites that
 * contain one of their DB mounts, and only example records on pages they may show. Every action
 * checks the IDs it receives here, not just the lists the screens show.
 */
final class BackendAccess
{
    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly ConnectionPool $connectionPool,
    ) {}

    public function isAdmin(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function canUseSite(string $identifier): bool
    {
        if ($this->isAdmin()) {
            return true;
        }
        return in_array($identifier, $this->sitesOfMounts(), true);
    }

    /** @throws \RuntimeException when the user may not use the site */
    public function assertSite(string $identifier): void
    {
        if (!$this->canUseSite($identifier)) {
            throw new \RuntimeException('You do not have access to this TYPO3 site.');
        }
    }

    /** True if the user may show the page (and it is inside their DB mounts). */
    public function canShowPage(int $pageUid): bool
    {
        $user = $this->user();
        if ($user === null || $pageUid <= 0) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        return BackendUtility::readPageAccess($pageUid, $user->getPagePermsClause(Permission::PAGE_SHOW)) !== false;
    }

    /**
     * A backend user that may be chosen as NOVA's posting user: exists, enabled, not an admin, not a
     * system maintainer and not the signed-in user. NOVA writes with that user's rights, so admins are never allowed.
     */
    public function isAllowedPostingUser(int $uid): bool
    {
        // Nor the signed-in user: a setup account is disabled after setup, which would stop deliveries.
        if ($uid <= 0 || $uid === $this->currentUserUid() || in_array($uid, self::systemMaintainers(), true)) {
            return false;
        }
        $row = $this->connectionPool->getConnectionForTable('be_users')
            ->select(['admin', 'username'], 'be_users', ['uid' => $uid, 'disable' => 0, 'deleted' => 0])->fetchAssociative();
        return is_array($row) && !(bool)$row['admin'] && !str_starts_with((string)$row['username'], '_cli_');
    }

    /** @return list<int> */
    public static function systemMaintainers(): array
    {
        return array_map('intval', (array)($GLOBALS['TYPO3_CONF_VARS']['SYS']['systemMaintainers'] ?? []));
    }

    /** @return list<string> identifiers of the sites the user's DB mounts belong to */
    private function sitesOfMounts(): array
    {
        $user = $this->user();
        if ($user === null) {
            return [];
        }
        $sites = [];
        foreach (array_map('intval', $user->getWebmounts()) as $mount) {
            if ($mount === 0) {
                // A mount on the page tree root covers every site.
                return array_map(static fn ($site) => $site->getIdentifier(), array_values($this->siteFinder->getAllSites()));
            }
            try {
                $sites[] = $this->siteFinder->getSiteByPageId($mount)->getIdentifier();
            } catch (\Throwable) {
                // Mount outside any site (e.g. a sys folder at the root): grants no site.
            }
        }
        return array_values(array_unique($sites));
    }

    public function currentUserUid(): int
    {
        return (int)($this->user()?->user['uid'] ?? 0);
    }

    private function user(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        return $user instanceof BackendUserAuthentication ? $user : null;
    }
}
