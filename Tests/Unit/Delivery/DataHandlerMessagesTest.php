<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Delivery;

use InSpace\NovaPublishing\Delivery\DataHandlerMessages;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DataHandlerMessagesTest extends TestCase
{
    #[Test]
    public function stripsTheLogPrefix(): void
    {
        self::assertSame('Attempt to insert record on page 6 not allowed', DataHandlerMessages::clean('[1.2]: Attempt to insert record on page 6 not allowed'));
    }

    #[Test]
    public function joinsDistinctMessages(): void
    {
        self::assertSame('TYPO3 did not save the item: a | b', DataHandlerMessages::refusal(['a', 'b', 'a']));
    }

    #[Test]
    public function staysWithinTheLimit(): void
    {
        self::assertLessThanOrEqual(DataHandlerMessages::MAX_REASON, mb_strlen(DataHandlerMessages::refusal([str_repeat('x', 3000)])));
    }

    #[Test]
    public function saysSoWhenTypo3GaveNoReason(): void
    {
        self::assertStringStartsWith('TYPO3 did not save the item and gave no reason.', DataHandlerMessages::refusal([]));
    }
}
