<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Delivery;

use InSpace\NovaPublishing\Delivery\PublicationIntent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PublicationIntentTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'publish is published' => [['publication_status' => 'publish', 'url' => '/blog/a'], false];
        yield 'draft stays draft' => [['publication_status' => 'draft', 'url' => '/blog/a'], true];
        yield 'missing status is draft' => [['url' => '/blog/a'], true];
        yield 'unknown status is draft' => [['publication_status' => 'live', 'url' => '/blog/a'], true];
        yield 'demo test URL stays draft' => [['publication_status' => 'publish', 'url' => '/lorem-ipsum-demo-informative/'], true];
        yield 'demo test URL, absolute and nested' => [['publication_status' => 'publish', 'url' => 'https://example.test/de/Lorem-Ipsum-Demo-Service'], true];
        yield 'demo test URL in content' => [['publication_status' => 'publish', 'content' => ['url' => '/lorem-ipsum-demo-category']], true];
        yield 'similar slug is not a test URL' => [['publication_status' => 'publish', 'url' => '/lorem-ipsum-demo-informative-2'], false];
    }

    #[Test]
    #[DataProvider('cases')]
    public function followsNovaWithTestUrlsAsDrafts(array $snapshot, bool $draft): void
    {
        self::assertSame($draft, PublicationIntent::isDraft($snapshot));
    }

    #[Test]
    public function draftOnlySettingOverridesPublish(): void
    {
        self::assertTrue(PublicationIntent::isDraft(['publication_status' => 'publish', 'url' => '/blog/a'], true));
        self::assertTrue(PublicationIntent::isDraft(['publication_status' => 'draft', 'url' => '/blog/a'], true));
    }
}
