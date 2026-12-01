<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Webhook;

use InSpace\NovaPublishing\Webhook\InvalidNotification;
use InSpace\NovaPublishing\Webhook\ReadyNotificationVerifier;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ReadyNotificationVerifierTest extends TestCase
{
    private const SITE = '23456789-2345-4345-8345-23456789abcd';
    private const SECRET = 'test-signing-secret';
    private const NOW = 1_800_000_000;

    private static function body(string $site = self::SITE): string
    {
        return '{"event":"content.ready","content_id":"10041","site":"' . $site . '","version":1}';
    }

    private static function sign(string $timestamp, string $body, string $secret = self::SECRET): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    #[Test]
    public function acceptsAValidNotification(): void
    {
        $ts = (string)self::NOW;
        $result = ReadyNotificationVerifier::verify(self::body(), $ts, self::sign($ts, self::body()), self::SECRET, self::SITE, self::NOW);
        self::assertSame(['content_id' => '10041', 'site' => self::SITE], $result);
    }

    #[Test]
    public function rejectsATamperedBody(): void
    {
        $ts = (string)self::NOW;
        try {
            ReadyNotificationVerifier::verify(self::body() . ' ', $ts, self::sign($ts, self::body()), self::SECRET, self::SITE, self::NOW);
            self::fail('Expected rejection');
        } catch (InvalidNotification $e) {
            self::assertSame('signature', $e->reason);
        }
    }

    #[Test]
    public function rejectsAStaleTimestamp(): void
    {
        $ts = (string)(self::NOW - 301);
        try {
            ReadyNotificationVerifier::verify(self::body(), $ts, self::sign($ts, self::body()), self::SECRET, self::SITE, self::NOW);
            self::fail('Expected rejection');
        } catch (InvalidNotification $e) {
            self::assertSame('timestamp', $e->reason);
        }
    }

    #[Test]
    public function rejectsACorrectlySignedNotificationForAnotherSite(): void
    {
        $other = '00000000-0000-4000-8000-000000000000';
        $ts = (string)self::NOW;
        try {
            ReadyNotificationVerifier::verify(self::body($other), $ts, self::sign($ts, self::body($other)), self::SECRET, self::SITE, self::NOW);
            self::fail('Expected rejection');
        } catch (InvalidNotification $e) {
            self::assertSame('site', $e->reason);
        }
    }

    #[Test]
    public function claimedSiteIgnoresGarbage(): void
    {
        self::assertSame(self::SITE, ReadyNotificationVerifier::claimedSite(self::body()));
        self::assertNull(ReadyNotificationVerifier::claimedSite('{"site":"not-a-uuid"}'));
        self::assertNull(ReadyNotificationVerifier::claimedSite('nope'));
    }
}
