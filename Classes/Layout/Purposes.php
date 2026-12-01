<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Layout;

/**
 * What an editor can ask NOVA to put into a field (standard §4 "Map a purpose").
 * Keys are posting-service source fields (PublishingSourceField); `kind` is the V1
 * template field kind; `fits` lists the native field types the purpose may fill.
 */
final class Purposes
{
    public const ALL = [
        'h1' => ['label' => 'Headline (H1)', 'kind' => 'text', 'fits' => ['text']],
        'title' => ['label' => 'SEO title', 'kind' => 'text', 'fits' => ['text']],
        'meta_description' => ['label' => 'Meta description', 'kind' => 'text', 'fits' => ['text']],
        'top_content' => ['label' => 'Introduction', 'kind' => 'rich_text', 'fits' => ['rich_text', 'text']],
        'bottom_content' => ['label' => 'Article body (without intro)', 'kind' => 'rich_text', 'fits' => ['rich_text']],
        'content' => ['label' => 'Full article body incl. H1', 'kind' => 'rich_text', 'fits' => ['rich_text']],
        'image_url' => ['label' => 'Main image', 'kind' => 'image', 'fits' => ['image']],
        'image_alt' => ['label' => 'Main image alt text', 'kind' => 'text', 'fits' => ['text']],
        'author_name' => ['label' => 'Author name', 'kind' => 'text', 'fits' => ['text']],
        'url' => ['label' => 'URL (becomes the slug)', 'kind' => 'text', 'fits' => ['slug']],
    ];

    /** @return array<string, string> purpose => label, compatible with a native field type */
    public static function forType(string $fieldType): array
    {
        $out = [];
        foreach (self::ALL as $key => $purpose) {
            if (in_array($fieldType, $purpose['fits'], true)) {
                $out[$key] = $purpose['label'];
            }
        }
        return $out;
    }

    public static function fits(string $purpose, string $fieldType): bool
    {
        return in_array($fieldType, self::ALL[$purpose]['fits'] ?? [], true);
    }
}
