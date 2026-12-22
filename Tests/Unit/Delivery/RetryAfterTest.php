<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Delivery;

use InSpace\NovaPublishing\Delivery\DeliveryRunner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RetryAfterTest extends TestCase
{
    #[Test]
    public function discoveryWaitsAsLongAsNovaAsks(): void
    {
        $now = 1_800_000_000;
        self::assertSame(120, DeliveryRunner::waitSeconds('120', $now));
        self::assertSame(300, DeliveryRunner::waitSeconds('300', $now));
        self::assertSame(600, DeliveryRunner::waitSeconds(gmdate('D, d M Y H:i:s', $now + 600) . ' GMT', $now));
    }

    #[Test]
    public function waitsAreBounded(): void
    {
        self::assertSame(60, DeliveryRunner::waitSeconds('', 1_800_000_000), 'none given: a minute');
        self::assertSame(60, DeliveryRunner::waitSeconds('5', 1_800_000_000));
        self::assertSame(60, DeliveryRunner::waitSeconds('garbage', 1_800_000_000));
        self::assertSame(3600, DeliveryRunner::waitSeconds('999999', 1_800_000_000));
    }
}
