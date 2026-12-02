<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Diagnostics;

use InSpace\NovaPublishing\Diagnostics\SiteEnvironment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SiteEnvironmentTest extends TestCase
{
    private const ENV = ['typo3' => '13.4.40', 'php' => '8.3.37', 'mode' => 'classic',
        'extensions' => ['news' => '12.3.2', 'nova_publishing' => '0.1.3', 'yoast_seo' => '10.1.0']];

    #[Test]
    public function listsVersionsAndExtensions(): void
    {
        self::assertSame('TYPO3 13.4.40 (classic), PHP 8.3.37; extensions: news 12.3.2, nova_publishing 0.1.3, yoast_seo 10.1.0',
            SiteEnvironment::format(self::ENV));
    }

    #[Test]
    public function cutsWholeEntriesAndCountsTheRest(): void
    {
        $text = SiteEnvironment::format(self::ENV, 75);
        self::assertSame('TYPO3 13.4.40 (classic), PHP 8.3.37; extensions: news 12.3.2 … +2 more', $text);
        self::assertLessThanOrEqual(75, mb_strlen($text));
    }

    #[Test]
    public function saysNoneWithoutExtensions(): void
    {
        self::assertStringEndsWith('extensions: none', SiteEnvironment::format(['extensions' => []] + self::ENV));
    }
}
