<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

/**
 * Draft or publish follows each delivery's `publication_status` from NOVA, like the WordPress
 * plugin. NOVA's demo test URLs always stay drafts, so test articles never go live. The
 * "Draft only" extension setting overrides NOVA: then every item stays a draft.
 */
final class PublicationIntent
{
    private const TEST_PATH = '#/(?:lorem-ipsum-demo-informative|lorem-ipsum-demo-service|lorem-ipsum-demo-category)(?:/|$)#i';

    public static function isDraft(array $snapshot, bool $forceDraft = false): bool
    {
        if ($forceDraft || self::isTestUrl($snapshot['url'] ?? ($snapshot['content']['url'] ?? null))) {
            return true;
        }
        return ($snapshot['publication_status'] ?? 'draft') !== 'publish';
    }

    public static function isTestUrl(mixed $url): bool
    {
        if (!is_string($url) || $url === '') {
            return false;
        }
        $path = parse_url($url, PHP_URL_PATH);
        return is_string($path) && preg_match(self::TEST_PATH, rawurldecode($path)) === 1;
    }
}
