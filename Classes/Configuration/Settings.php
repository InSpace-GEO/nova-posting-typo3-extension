<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Configuration;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * Site-wide settings from Admin Tools → Settings → Extension Configuration → nova_publishing
 * (ext_conf_template.txt). Only system maintainers can change them, so a setup user who was
 * granted the NOVA modules cannot.
 */
final class Settings
{
    /**
     * @param bool $forceDraft every delivered item is saved hidden, whatever NOVA asks for
     * @param list<int> $postingUserGroups when not empty, only members of these backend groups can be posting users
     * @param bool $pollingOnly the ready webhook is off; the delivery job asks NOVA for new content on every run
     */
    public function __construct(
        public readonly bool $forceDraft = false,
        public readonly array $postingUserGroups = [],
        public readonly bool $pollingOnly = false,
    ) {}

    public static function load(): self
    {
        try {
            $config = (array)(new ExtensionConfiguration())->get('nova_publishing');
        } catch (\Throwable) {
            // Not configured yet (fresh install, or an update before the settings were saved): defaults.
            $config = [];
        }
        return self::fromArray($config);
    }

    /** @param array<string, mixed> $config */
    public static function fromArray(array $config): self
    {
        return new self(
            forceDraft: (bool)($config['forceDraft'] ?? false),
            postingUserGroups: self::uidList((string)($config['postingUserGroups'] ?? '')),
            pollingOnly: (bool)($config['pollingOnly'] ?? false),
        );
    }

    /** @return list<int> positive UIDs from a comma-separated list; anything else is ignored */
    public static function uidList(string $value): array
    {
        $uids = array_map(intval(...), array_filter(array_map(trim(...), explode(',', $value)), static fn (string $v): bool => ctype_digit($v)));
        return array_values(array_unique(array_filter($uids, static fn (int $uid): bool => $uid > 0)));
    }
}
