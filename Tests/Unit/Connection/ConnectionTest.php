<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Connection;

use InSpace\NovaPublishing\Connection\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    #[Test]
    public function aConnectionWithoutWebhookSecretCanPoll(): void
    {
        self::assertTrue((new Connection(1, 'main', 'https://posting.example.com', 'site', 'nova_pk_x', '', 3, null))->isComplete());
    }

    #[Test]
    public function aConnectionNeedsTokenAndPostingUser(): void
    {
        self::assertFalse((new Connection(1, 'main', 'https://posting.example.com', 'site', '', 'secret', 3, null))->isComplete());
        self::assertFalse((new Connection(1, 'main', 'https://posting.example.com', 'site', 'nova_pk_x', 'secret', 0, null))->isComplete());
    }
}
