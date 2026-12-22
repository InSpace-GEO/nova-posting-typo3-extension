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
        $settings = Settings::fromArray(['forceDraft' => '1', 'postingUserGroups' => ' 3, 7,3 ,x, -2, 0', 'pollingOnly' => '1']);
        self::assertTrue($settings->forceDraft);
        self::assertTrue($settings->pollingOnly);
        self::assertSame([3, 7], $settings->postingUserGroups);
    }
}
