<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Security;

use InSpace\NovaPublishing\Configuration\Settings;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\BackendGroupMountOption;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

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
        private readonly Settings $settings,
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
     * The backend users the signed-in user may choose as NOVA's posting user, uid => label.
     * NOVA writes with that user's rights, so the same rules guard the list and the save:
     *
     * - never an admin, a system maintainer, a CLI user, a disabled user or the signed-in user;
     * - when the "Posting user groups" setting lists groups: only users directly in one of them;
     * - a signed-in user who is not an admin: only users whose DB mounts all lie inside the
     *   sites they can use themselves (or, for a mount outside every site, inside their own mounts).
     *
     * @return array<int, string>
     */
    public function postingUserCandidates(): array
    {
        $rows = $this->connectionPool->getConnectionForTable('be_users')
            ->select(['uid', 'username', 'realName', 'admin', 'usergroup'], 'be_users', ['disable' => 0, 'deleted' => 0], [], ['username' => 'ASC'])
            ->fetchAllAssociative();
        $users = [];
        foreach ($rows as $row) {
            if ($this->passes($row)) {
                $users[(int)$row['uid']] = $row['username'] . ($row['realName'] ? ' (' . $row['realName'] . ')' : '');
            }
        }
        return $users;
    }

    public function isAllowedPostingUser(int $uid): bool
    {
        if ($uid <= 0) {
            return false;
        }
        $row = $this->connectionPool->getConnectionForTable('be_users')
            ->select(['uid', 'username', 'admin', 'usergroup'], 'be_users', ['uid' => $uid, 'disable' => 0, 'deleted' => 0])->fetchAssociative();
        return is_array($row) && $this->passes($row);
    }

    /** @param array<string, mixed> $row an enabled be_users row */
    private function passes(array $row): bool
    {
        $uid = (int)$row['uid'];
        if (!self::isEligibleAccount($row, $this->currentUserUid(), self::systemMaintainers())
            || !self::isInAllowedGroups((string)$row['usergroup'], $this->settings->postingUserGroups)) {
            return false;
        }
        return $this->isAdmin() || $this->mountsWithinOwnSites($uid);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<int> $maintainers
     */
    public static function isEligibleAccount(array $row, int $currentUserUid, array $maintainers): bool
    {
        $uid = (int)$row['uid'];
        // Nor the signed-in user: a setup account is disabled after setup, which would stop deliveries.
        return $uid > 0 && $uid !== $currentUserUid && !in_array($uid, $maintainers, true)
            && !(bool)$row['admin'] && !str_starts_with((string)$row['username'], '_cli_');
    }

    /** @param list<int> $allowedGroups empty = any group */
    public static function isInAllowedGroups(string $usergroup, array $allowedGroups): bool
    {
        return $allowedGroups === [] || array_intersect(Settings::uidList($usergroup), $allowedGroups) !== [];
    }

    /**
     * The DB mounts set on the user and (with "Mount from groups") its groups, before TYPO3 drops the
     * ones the user can't currently show: page permissions can change later, the mounts are the intent.
     *
     * @return list<int>
     */
    private static function configuredMounts(BackendUserAuthentication $user): array
    {
        $mounts = GeneralUtility::intExplode(',', (string)($user->user['db_mountpoints'] ?? ''), true);
        if ((new BackendGroupMountOption((int)($user->user['options'] ?? 0)))->shouldUserIncludePageMountsFromAssociatedGroups()) {
            foreach ($user->userGroups as $group) {
                $mounts = [...$mounts, ...GeneralUtility::intExplode(',', (string)($group['db_mountpoints'] ?? ''), true)];
            }
        }
        return array_values(array_unique($mounts));
    }

    /** Every configured DB mount of the candidate lies inside the signed-in (non-admin) user's sites or mounts. */
    private function mountsWithinOwnSites(int $candidateUid): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }
        $candidate = GeneralUtility::makeInstance(BackendUserAuthentication::class);
        $candidate->setBeUserByUid($candidateUid);
        if (!is_array($candidate->user)) {
            return false;
        }
        $candidate->fetchGroupData();
        $ownSites = $this->sitesOfMounts();
        $allSites = array_map(static fn ($site) => $site->getIdentifier(), array_values($this->siteFinder->getAllSites()));
        foreach (self::configuredMounts($candidate) as $mount) {
            if ($mount === 0) {
                // The whole page tree: only for a setup user who can use every site.
                if (array_diff($allSites, $ownSites) !== []) {
                    return false;
                }
                continue;
            }
            try {
                $site = $this->siteFinder->getSiteByPageId($mount)->getIdentifier();
            } catch (\Throwable) {
                $site = null;
            }
            $inside = $site !== null ? in_array($site, $ownSites, true) : $user->isInWebMount($mount) !== null;
            if (!$inside) {
                return false;
            }
        }
        return true;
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
