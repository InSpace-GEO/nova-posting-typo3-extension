<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Delivery;

use TYPO3\HtmlSanitizer\Behavior;
use TYPO3\HtmlSanitizer\Behavior\Attr\UriAttrValueBuilder;
use TYPO3\HtmlSanitizer\Sanitizer;
use TYPO3\HtmlSanitizer\Visitor\CommonVisitor;

/**
 * Cleans delivered text before it is saved, so imported content can't carry markup the site
 * would not accept from an editor.
 *
 * - Rich text: an allowlist for article content, enforced with typo3/html-sanitizer (the
 *   library TYPO3 core uses for its own HTML sanitizing). Allowed: headings, paragraphs,
 *   lists, emphasis, quotes, code, tables, figures, links (http, https, mailto, tel, relative)
 *   and images (https only). Everything else is removed: scripts, iframes, forms, SVG, `style`
 *   and `class` attributes, event handlers and `javascript:`/`data:` URLs. It runs on every
 *   save, whatever the site's RTE or frontend sanitizer settings are, and needs no web request
 *   (deliveries run in the Scheduler).
 * - Plain text: no markup at all (also none hidden in HTML entities) and no control characters.
 */
final class ContentSanitizer
{
    private const ALLOWED_TAGS = [
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'span', 'section', 'article',
        'blockquote', 'pre', 'code', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'figure', 'figcaption',
        'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup', 'small', 'mark', 'cite', 'q', 'abbr', 'del', 'ins',
        'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'br', 'hr', 'a', 'img',
    ];

    /** Elements removed together with their content. */
    private const DROPPED_WITH_CONTENT = 'script|style|iframe|frame|frameset|object|embed|applet|svg|math|template|noscript|textarea|select|title|head';

    private static ?Sanitizer $sanitizer = null;

    public static function richText(string $html): string
    {
        $html = self::withoutControlCharacters($html);
        $html = (string)preg_replace('#<(' . self::DROPPED_WITH_CONTENT . ')\b.*?</\1\s*>#is', '', $html);
        // Unknown tags are unwrapped (their text stays); the sanitizer below is what enforces the allowlist.
        $html = strip_tags($html, self::ALLOWED_TAGS);
        self::$sanitizer ??= self::buildSanitizer();
        return trim(self::$sanitizer->sanitize($html));
    }

    public static function plainText(string $value): string
    {
        // A space after block ends, so "<p>a</p><p>b</p>" reads "a b".
        $text = strip_tags((string)preg_replace('#</(p|h[1-6]|li|div|blockquote)>|<br\s*/?>#i', '$0 ', $value));
        // Decoding can reveal markup that was entity-encoded ("&lt;script&gt;"): strip again.
        $text = strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return trim((string)preg_replace('/[ \t]{2,}/', ' ', self::withoutControlCharacters($text)));
    }

    private static function withoutControlCharacters(string $value): string
    {
        // Keeps tab and line breaks; drops other C0 controls, DEL and invalid UTF-8.
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        return $clean ?? (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', mb_convert_encoding($value, 'UTF-8', 'UTF-8'));
    }

    private static function buildSanitizer(): Sanitizer
    {
        $common = [new Behavior\Attr('id'), new Behavior\Attr('lang'), new Behavior\Attr('dir')];
        $tags = [];
        foreach (array_diff(self::ALLOWED_TAGS, ['th', 'td', 'br', 'hr', 'a', 'img']) as $name) {
            $tags[$name] = (new Behavior\Tag($name, Behavior\Tag::ALLOW_CHILDREN))->addAttrs(...$common);
        }
        $tags['ol']->addAttrs(new Behavior\Attr('start'), new Behavior\Attr('type'), new Behavior\Attr('reversed'));
        $tags['abbr']->addAttrs(new Behavior\Attr('title'));
        foreach (['th', 'td'] as $cell) {
            $tags[$cell] = (new Behavior\Tag($cell, Behavior\Tag::ALLOW_CHILDREN))
                ->addAttrs(...$common)->addAttrs(new Behavior\Attr('colspan'), new Behavior\Attr('rowspan'), new Behavior\Attr('scope'));
        }
        $tags['br'] = new Behavior\Tag('br');
        $tags['hr'] = new Behavior\Tag('hr');

        $href = (new Behavior\Attr('href'))->addValues(
            ...(new UriAttrValueBuilder())->allowLocal(true)->allowSchemes('http', 'https', 'mailto', 'tel')->getValues());
        $tags['a'] = (new Behavior\Tag('a', Behavior\Tag::ALLOW_CHILDREN))
            ->addAttrs(...$common)->addAttrs($href, new Behavior\Attr('title'), new Behavior\Attr('rel'), new Behavior\Attr('hreflang'));
        $src = (new Behavior\Attr('src', Behavior\Attr::MANDATORY))->addValues(
            ...(new UriAttrValueBuilder())->allowSchemes('https')->getValues());
        $tags['img'] = (new Behavior\Tag('img', Behavior\Tag::PURGE_WITHOUT_ATTRS))
            ->addAttrs(...$common)->addAttrs($src, ...array_map(static fn (string $n) => new Behavior\Attr($n), ['alt', 'title', 'width', 'height', 'loading']));

        $behavior = (new Behavior())
            ->withFlags(Behavior::REMOVE_UNEXPECTED_CHILDREN)
            ->withName('nova-delivery')
            ->withTags(...array_values($tags));
        return new Sanitizer($behavior, new CommonVisitor($behavior));
    }
}
