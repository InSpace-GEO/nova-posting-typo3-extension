<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Layout;

use InSpace\NovaPublishing\Delivery\LayoutWriter;
use InSpace\NovaPublishing\Layout\TemplateProjector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TemplateProjectorTest extends TestCase
{
    private static function revision(array $rules): array
    {
        $field = static fn (string $column, string $type, bool $required = false) => [
            'label' => ucfirst($column), 'group' => 'Article', 'type' => $type, 'required' => $required, 'column' => $column,
        ];
        return [
            'capture' => ['fields' => [
                'news:1:title' => $field('title', 'text', true),
                'news:1:bodytext' => $field('bodytext', 'rich_text'),
                'news:1:fal_media' => $field('fal_media', 'image'),
                'news:1:author' => $field('author', 'text'),
            ]],
            'rules' => $rules,
        ];
    }

    #[Test]
    public function projectsOnlyMappedFieldsAsAV1Template(): void
    {
        $template = TemplateProjector::project(['uid' => 1, 'name' => 'Blog', 'nova_page_type' => 'informative'], self::revision([
            'news:1:title' => ['mode' => 'map', 'purpose' => 'h1'],
            'news:1:bodytext' => ['mode' => 'map', 'purpose' => 'bottom_content'],
            'news:1:author' => ['mode' => 'omit', 'purpose' => ''],
        ]));
        self::assertSame('informative', $template['page_type']);
        self::assertSame(1, $template['definition']['version']);
        self::assertSame(['rich_text', 'text'], array_column($template['definition']['fields'], 'kind'));
        self::assertSame(['bottom_content', 'h1'], array_column($template['mapping']['fields'], 'source_field'));
        self::assertTrue($template['definition']['fields'][1]['required']);
    }

    #[Test]
    public function aMappedImageCarriesItsAltText(): void
    {
        $template = TemplateProjector::project(['uid' => 1, 'name' => 'Blog', 'nova_page_type' => 'informative'], self::revision([
            'news:1:fal_media' => ['mode' => 'map', 'purpose' => 'image_url'],
        ]));
        self::assertSame(['image_url', 'image_alt'], array_column($template['mapping']['fields'], 'source_field'));
        self::assertSame(TemplateProjector::altFieldId('news:1:fal_media'), $template['mapping']['fields'][1]['field_id']);
    }

    #[Test]
    public function refusesAPurposeThatDoesNotFitTheField(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TemplateProjector::project(['uid' => 1, 'name' => 'Blog', 'nova_page_type' => 'informative'], self::revision([
            'news:1:title' => ['mode' => 'map', 'purpose' => 'image_url'],
        ]));
    }

    #[Test]
    public function refusesALayoutWithNothingMapped(): void
    {
        $this->expectExceptionMessage('Map at least one field');
        TemplateProjector::project(['uid' => 1, 'name' => 'Blog', 'nova_page_type' => 'informative'], self::revision([]));
    }

    #[Test]
    public function slugSegmentUsesTheLastPathSegmentAndTransliterates(): void
    {
        self::assertSame('bueroreinigung-mainz', LayoutWriter::slugSegment('https://example.test/leistungen/Büroreinigung-Mainz.html'));
        self::assertSame('strasse-reinigen', LayoutWriter::slugSegment('/blog/straße reinigen/'));
    }
}
