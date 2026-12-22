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
     * - never a user with a DB mount on the page tree root (it would reach every site);
     * - a signed-in user who is not an admin: only users whose DB mounts all lie inside their own
     *   DB mounts (the same page or below it), so they can't hand NOVA more page access than they have.
     *
     * Every delivery checks the posting user again (PostingActor), including that none of its DB
     * mounts lies in another TYPO3 site than the connection's.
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
            || !$this->settings->allowsPostingUserGroups((string)$row['usergroup'])) {
            return false;
        }
        $candidate = self::loadUser($uid);
        if ($candidate === null) {
            return false;
        }
        $mounts = self::configuredMounts($candidate);
        if (in_array(0, $mounts, true)) {
            return false;
        }
        return $this->isAdmin() || $this->mountsWithinOwnMounts($mounts);
    }

    /** The delivery check (postingUserProblem) for a stored posting user, for the connection screen. */
    public function storedPostingUserProblem(int $uid, string $typo3Site): string
    {
        $user = $uid > 0 ? self::loadUser($uid) : null;
        if ($user === null || ($user->user['disable'] ?? 1)) {
            return 'The posting user is missing or disabled.';
        }
        return self::postingUserProblem($user, $this->settings, $typo3Site, $this->siteFinder);
    }

    /**
     * Why this posting user may not write for a connection to $typo3Site ('' = it may): checked on
     * every delivery, so a user chosen under an older version, or changed since, is stopped.
     */
    public static function postingUserProblem(BackendUserAuthentication $user, Settings $settings, string $typo3Site, SiteFinder $siteFinder): string
    {
        $row = is_array($user->user) ? $user->user : [];
        if (!self::isEligibleAccount($row, 0, self::systemMaintainers())) {
            return 'The posting user is an admin, a system maintainer or a CLI user. Choose a normal backend user on the NOVA connection screen.';
        }
        if (!$settings->allowsPostingUserGroups((string)($row['usergroup'] ?? ''))) {
            return $settings->problem !== '' ? $settings->problem : 'The posting user is not in one of the groups set in "Posting user groups".';
        }
        foreach (self::configuredMounts($user) as $mount) {
            if ($mount === 0) {
                return 'The posting user has a DB mount on the page tree root, which reaches every site. Give it mounts inside this site only.';
            }
            try {
                $site = $siteFinder->getSiteByPageId($mount)->getIdentifier();
            } catch (\Throwable) {
                continue; // outside every site (e.g. a storage folder): not another site
            }
            if ($site !== $typo3Site) {
                return sprintf('The posting user has a DB mount (page %d) in another TYPO3 site.', $mount);
            }
        }
        return '';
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

    /**
     * The DB mounts set on the user and (with "Mount from groups") its groups, before TYPO3 drops the
     * ones the user can't currently show: page permissions can change later, the mounts are the intent.
     *
     * @return list<int>
     */
    public static function configuredMounts(BackendUserAuthentication $user): array
    {
        $mounts = GeneralUtility::intExplode(',', (string)($user->user['db_mountpoints'] ?? ''), true);
        if ((new BackendGroupMountOption((int)($user->user['options'] ?? 0)))->shouldUserIncludePageMountsFromAssociatedGroups()) {
            foreach ($user->userGroups as $group) {
                $mounts = [...$mounts, ...GeneralUtility::intExplode(',', (string)($group['db_mountpoints'] ?? ''), true)];
            }
        }
        return array_values(array_unique($mounts));
    }

    /** @param list<int> $mounts the candidate's configured DB mounts (none is 0) */
    private function mountsWithinOwnMounts(array $mounts): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }
        foreach ($mounts as $mount) {
            // Inside one of the signed-in user's DB mounts (that page or below it), as TYPO3 itself checks.
            if ($user->isInWebMount($mount) === null) {
                return false;
            }
        }
        return true;
    }

    private static function loadUser(int $uid): ?BackendUserAuthentication
    {
        $user = GeneralUtility::makeInstance(BackendUserAuthentication::class);
        $user->setBeUserByUid($uid);
        if (!is_array($user->user)) {
            return null;
        }
        $user->fetchGroupData();
        return $user;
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
