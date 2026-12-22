<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Configuration;

/**
 * Site-wide settings from Admin Tools → Settings → Extension Configuration → nova_publishing
 * (ext_conf_template.txt). Only system maintainers can change them, so a setup user who was
 * granted the NOVA modules cannot.
 *
 * Read straight from $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'], never through
 * ExtensionConfiguration::get(): that writes settings.php when the extension has no entry yet,
 * and the webhook middleware runs on every frontend request.
 */
final class Settings
{
    /**
     * @param bool $forceDraft every delivered item is saved hidden, whatever NOVA asks for
     * @param list<int> $postingUserGroups when not empty, only members of these backend groups can be posting users
     * @param bool $pollingOnly the ready webhook is off; the delivery job asks NOVA for new content on every run
     * @param string $problem why the stored settings could not be read as entered ('' = fine); no
     *        user can then be a posting user (and if nothing could be read, Draft only and Polling only are on)
     */
    public function __construct(
        public readonly bool $forceDraft = false,
        public readonly array $postingUserGroups = [],
        public readonly bool $pollingOnly = false,
        public readonly string $problem = '',
    ) {}

    public static function load(): self
    {
        $config = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nova_publishing'] ?? [];
        if (!is_array($config)) {
            return self::failClosed('The nova_publishing extension configuration is not a list of settings.');
        }
        return self::fromArray($config);
    }

    /** @param array<string, mixed> $config */
    public static function fromArray(array $config): self
    {
        $groups = trim((string)($config['postingUserGroups'] ?? ''));
        $uids = self::uidList($groups);
        $entries = array_filter(array_map(trim(...), explode(',', $groups)), static fn (string $v): bool => $v !== '');
        $invalid = array_filter($entries, static fn (string $v): bool => !ctype_digit($v) || (int)$v === 0);
        if ($invalid !== []) {
            // A group name or typo must not turn the restriction off: nobody passes until it is fixed.
            return new self(
                forceDraft: (bool)($config['forceDraft'] ?? false),
                postingUserGroups: $uids,
                pollingOnly: (bool)($config['pollingOnly'] ?? false),
                problem: '"Posting user groups" must list backend group UIDs (numbers, comma-separated), e.g. 4,7. Until it does, nobody can be a posting user.',
            );
        }
        return new self(
            forceDraft: (bool)($config['forceDraft'] ?? false),
            postingUserGroups: $uids,
            pollingOnly: (bool)($config['pollingOnly'] ?? false),
        );
    }

    /** True if a backend user in these groups (comma-separated UIDs) may be a posting user. */
    public function allowsPostingUserGroups(string $usergroup): bool
    {
        if ($this->problem !== '') {
            return false;
        }
        return $this->postingUserGroups === [] || array_intersect(self::uidList($usergroup), $this->postingUserGroups) !== [];
    }

    /** @return list<int> positive UIDs from a comma-separated list; anything else is ignored */
    public static function uidList(string $value): array
    {
        $uids = array_map(intval(...), array_filter(array_map(trim(...), explode(',', $value)), static fn (string $v): bool => ctype_digit($v)));
        return array_values(array_unique(array_filter($uids, static fn (int $uid): bool => $uid > 0)));
    }

    private static function failClosed(string $problem): self
    {
        return new self(forceDraft: true, postingUserGroups: [], pollingOnly: true, problem: $problem);
    }
}
