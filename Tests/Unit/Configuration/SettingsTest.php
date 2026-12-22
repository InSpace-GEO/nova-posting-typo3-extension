<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Configuration;

use InSpace\NovaPublishing\Configuration\Settings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    #[Test]
    public function defaultsAreOff(): void
    {
        $settings = Settings::fromArray([]);
        self::assertFalse($settings->forceDraft);
        self::assertSame([], $settings->postingUserGroups);
        self::assertFalse($settings->pollingOnly);
    }

    #[Test]
    public function readsTheExtensionConfiguration(): void
    {
        $settings = Settings::fromArray(['forceDraft' => '1', 'postingUserGroups' => ' 3, 7,3 ,', 'pollingOnly' => '1']);
        self::assertTrue($settings->forceDraft);
        self::assertTrue($settings->pollingOnly);
        self::assertSame([3, 7], $settings->postingUserGroups);
        self::assertSame('', $settings->problem);
    }

    #[Test]
    public function postingUserGroupsLimitTheChoice(): void
    {
        self::assertTrue(Settings::fromArray([])->allowsPostingUserGroups('1,4'), 'no setting: any group');
        self::assertTrue(Settings::fromArray(['postingUserGroups' => '4'])->allowsPostingUserGroups('1,4'));
        self::assertFalse(Settings::fromArray(['postingUserGroups' => '7'])->allowsPostingUserGroups('1,4'));
        self::assertFalse(Settings::fromArray(['postingUserGroups' => '7'])->allowsPostingUserGroups(''));
    }

    #[Test]
    public function anInvalidGroupListAllowsNobody(): void
    {
        foreach (['NOVA posting', '4, x', '-2', '0', '4;7'] as $value) {
            $settings = Settings::fromArray(['postingUserGroups' => $value]);
            self::assertNotSame('', $settings->problem, $value);
            self::assertFalse($settings->allowsPostingUserGroups('4,7'), $value);
        }
    }

    #[Test]
    public function unreadableConfigurationSwitchesTheProtectionsOn(): void
    {
        $previous = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nova_publishing'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nova_publishing'] = 'broken';
        try {
            $settings = Settings::load();
        } finally {
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nova_publishing'] = $previous;
        }
        self::assertTrue($settings->forceDraft);
        self::assertTrue($settings->pollingOnly);
        self::assertFalse($settings->allowsPostingUserGroups('4'));
    }

    #[Test]
    public function missingConfigurationMeansDefaults(): void
    {
        $previous = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'] ?? null;
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nova_publishing']);
        try {
            $settings = Settings::load();
        } finally {
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'] = $previous;
        }
        self::assertFalse($settings->forceDraft);
        self::assertSame('', $settings->problem);
    }
}
