<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Delivery;

use InSpace\NovaPublishing\Delivery\SnapshotRejected;
use InSpace\NovaPublishing\Delivery\SnapshotVerifier;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SnapshotVerifierTest extends TestCase
{
    private const SITE = '23456789-2345-4345-8345-23456789abcd';
    private const DELIVERY = '11111111-1111-4111-8111-111111111111';
    private const ATTEMPT = '22222222-2222-4222-8222-222222222222';

    private static function raw(): string
    {
        // Whitespace is deliberate: the ETag covers the exact bytes, not a re-serialization.
        return '{"id":"' . self::DELIVERY . '", "site_id":"' . self::SITE . '","content_item_version_id":"90071992547409930",'
            . '"version_number":1,"source_sha256":"' . str_repeat('a', 64) . '","configuration":null,'
            . '"content":{"h1":"Hallo","content":"<h1>Hallo</h1><p>Tekst</p>"}}';
    }

    private static function discovered(): array
    {
        return ['delivery_id' => self::DELIVERY, 'content_item_version_id' => '90071992547409930', 'source_sha256' => str_repeat('a', 64)];
    }

    #[Test]
    public function acceptsMatchingBytesAndKeepsBigIdsAsStrings(): void
    {
        $raw = self::raw();
        $snapshot = SnapshotVerifier::verify($raw, '"' . hash('sha256', $raw) . '"', self::ATTEMPT, self::SITE, self::discovered());
        self::assertSame('90071992547409930', $snapshot['content_item_version_id']);
    }

    #[Test]
    public function rejectsAnEtagOfReserializedJson(): void
    {
        $raw = self::raw();
        $reserialized = json_encode(json_decode($raw, true));
        $this->expectException(SnapshotRejected::class);
        SnapshotVerifier::verify($raw, '"' . hash('sha256', $reserialized) . '"', self::ATTEMPT, self::SITE, self::discovered());
    }

    #[Test]
    public function refusesToProceedWithoutAnAttemptHeader(): void
    {
        $raw = self::raw();
        try {
            SnapshotVerifier::verify($raw, SnapshotVerifier::expectedEtag($raw), null, self::SITE, self::discovered());
            self::fail('Expected rejection');
        } catch (SnapshotRejected $e) {
            self::assertSame('attempt_missing', $e->reason);
            self::assertFalse($e->reportable);
        }
    }

    #[Test]
    public function rejectsADigestThatDiffersFromDiscovery(): void
    {
        $raw = self::raw();
        $discovered = ['source_sha256' => str_repeat('b', 64)] + self::discovered();
        $this->expectExceptionMessage('source_sha256');
        SnapshotVerifier::verify($raw, SnapshotVerifier::expectedEtag($raw), self::ATTEMPT, self::SITE, $discovered);
    }
}
