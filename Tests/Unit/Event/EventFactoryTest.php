<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Event;

use InSpace\NovaPublishing\Event\EventFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EventFactoryTest extends TestCase
{
    private const SNAPSHOT = [
        'id' => '11111111-1111-4111-8111-111111111111',
        'content_item_version_id' => '42',
        'version_number' => 3,
        'source_sha256' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ];

    private static function build(string $kind, array $evidence = []): array
    {
        return EventFactory::build($kind, 'AAAAAAAA-0000-4000-8000-000000000000', 'site-uuid', self::SNAPSHOT, 'attempt-uuid', '"etag"', $evidence);
    }

    #[Test]
    public function receivedCompleteCarriesOnlyTheRequiredIdentity(): void
    {
        self::assertSame([
            'event_id' => 'aaaaaaaa-0000-4000-8000-000000000000',
            'kind' => 'received_complete',
            'site_id' => 'site-uuid',
            'delivery_id' => self::SNAPSHOT['id'],
            'content_item_version_id' => '42',
            'version_number' => 3,
            'source_sha256' => self::SNAPSHOT['source_sha256'],
            'attempt_id' => 'attempt-uuid',
            'delivery_etag' => '"etag"',
        ], self::build(EventFactory::RECEIVED_COMPLETE));
    }

    #[Test]
    public function successRequiresPublicationEvidence(): void
    {
        $this->expectExceptionMessage('requires published_at');
        self::build(EventFactory::PUBLICATION_SUCCEEDED, ['publication_ref' => 'typo3:pages:1']);
    }

    #[Test]
    public function failureRejectsPublicationFields(): void
    {
        $this->expectExceptionMessage('does not accept: publication_ref');
        self::build(EventFactory::PUBLICATION_FAILED, ['reason' => 'x', 'publication_ref' => 'typo3:pages:1']);
    }

    #[Test]
    public function draftSuccessCanReportAProvisionalUrl(): void
    {
        $event = self::build(EventFactory::PUBLICATION_SUCCEEDED, [
            'published_at' => '2026-11-27T10:00:00+00:00',
            'publication_ref' => 'typo3:pages:12;operation:x',
            'publication' => ['url' => 'https://example.test/advies/a', 'url_status' => 'provisional'],
        ]);
        self::assertSame('provisional', $event['publication']['url_status']);
    }
}
