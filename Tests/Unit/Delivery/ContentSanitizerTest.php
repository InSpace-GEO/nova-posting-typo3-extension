<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Delivery;

use InSpace\NovaPublishing\Delivery\ContentSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ContentSanitizerTest extends TestCase
{
    #[Test]
    public function richTextKeepsOrdinaryFormatting(): void
    {
        $html = '<h2 id="intro">Title</h2><p>Text with <strong>bold</strong>, <em>italic</em>, <a href="https://example.com/a" rel="nofollow">a link</a>, <a href="/kontakt">a local link</a> and <a href="#intro">an anchor</a>.</p>'
            . '<ul><li>One</li></ul><table><tbody><tr><th scope="row">A</th><td colspan="2">B</td></tr></tbody></table>'
            . '<figure><img src="https://cdn.example.com/a.webp" alt="A picture"><figcaption>Caption</figcaption></figure>';
        self::assertSame($html, ContentSanitizer::richText($html));
    }

    public static function unsafeRichText(): iterable
    {
        yield 'script tag' => ['<p>a</p><script>alert(1)</script>', ['<script', 'alert(1)</script']];
        yield 'event handler' => ['<p onclick="alert(1)">a</p>', ['onclick']];
        yield 'javascript link' => ['<a href="javascript:alert(1)">x</a>', ['javascript:']];
        yield 'iframe' => ['<iframe src="https://evil.example"></iframe>', ['<iframe']];
        yield 'style attribute' => ['<p style="background:url(javascript:alert(1))">a</p>', ['javascript:']];
        yield 'svg' => ['<svg><script>alert(1)</script></svg>', ['<svg', '<script']];
        yield 'class attribute' => ['<p class="x">a</p>', ['class=']];
        yield 'data image' => ['<img src="data:image/png;base64,AAAA" alt="x">', ['data:']];
        yield 'http image' => ['<img src="http://example.com/a.png" alt="x">', ['<img']];
        yield 'form' => ['<form action="https://evil.example"><input name="a"></form>', ['<form', '<input']];
        yield 'encoded javascript link' => ['<a href="jav&#x09;ascript:alert(1)">x</a>', ['ascript:']];
        yield 'prefixed event handler' => ['<p xmlns:x="a" x:onclick="alert(1)">t</p>', ['onclick', 'xmlns']];
        yield 'prefixed link' => ['<p xlink:href="javascript:alert(1)">t</p>', ['xlink', 'javascript:']];
        yield 'namespace declaration payload' => ['<div xmlns:x="&quot;&gt;&lt;img src=x onerror=alert(1)&gt;">t</div>', ['xmlns', 'onerror', '<img']];
    }

    #[Test]
    public function richTextKeepsTheTextOfRemovedWrappers(): void
    {
        self::assertSame('<p>Kept text</p>', ContentSanitizer::richText('<p><font color="red">Kept text</font></p>'));
        self::assertSame('<p>a</p>', ContentSanitizer::richText('<p>a</p><script>alert(1)</script><style>p{}</style>'));
    }

    /** @param list<string> $forbidden */
    #[Test]
    #[DataProvider('unsafeRichText')]
    public function richTextRemovesUnsafeMarkup(string $html, array $forbidden): void
    {
        $clean = ContentSanitizer::richText($html);
        foreach ($forbidden as $needle) {
            self::assertStringNotContainsStringIgnoringCase($needle, $clean);
        }
    }

    public static function plainText(): iterable
    {
        yield 'tags removed, blocks spaced' => ['<p>One</p><p>Two <b>three</b></p>', 'One Two three'];
        yield 'entities decoded' => ['Caf&eacute; &amp; Bar', 'Café & Bar'];
        yield 'encoded markup removed' => ['Hello &lt;script&gt;alert(1)&lt;/script&gt; world', 'Hello alert(1) world'];
        yield 'control characters removed' => ["A\x00B\x07C", 'ABC'];
        yield 'line breaks kept' => ["Line 1\nLine 2", "Line 1\nLine 2"];
        yield 'plain text unchanged' => ['Fensterreinigung in München: 5 Tipps', 'Fensterreinigung in München: 5 Tipps'];
        yield 'encoded less-than kept' => ['Kinder &lt;6 Jahre: Eintritt frei', 'Kinder <6 Jahre: Eintritt frei'];
        yield 'encoded less-than before a symbol kept' => ['Prijzen &lt;€50 en meer', 'Prijzen <€50 en meer'];
        yield 'raw comparison kept' => ['a < b and c > d', 'a < b and c > d'];
        yield 'raw less-than kept' => ['Kinder <6 Jahre: Eintritt frei', 'Kinder <6 Jahre: Eintritt frei'];
        yield 'raw less-than before a symbol kept' => ['Preise <€50', 'Preise <€50'];
        yield 'comment removed' => ['a<!-- hidden -->b', 'ab'];
        yield 'unclosed tag removed' => ['Text <script src=x', 'Text'];
        yield 'encoded tag with attributes removed' => ['&lt;img src=x onerror=alert(1)&gt;ok', 'ok'];
    }

    #[Test]
    #[DataProvider('plainText')]
    public function plainTextHasNoMarkup(string $value, string $expected): void
    {
        self::assertSame($expected, ContentSanitizer::plainText($value));
    }

    #[Test]
    public function aValidLinkSurvivesAnInvalidPrefixedOne(): void
    {
        self::assertSame(
            '<a href="https://example.com/ok">t</a>',
            ContentSanitizer::richText('<a xmlns:xlink="http://www.w3.org/1999/xlink" xlink:href="javascript:alert(1)" href="https://example.com/ok">t</a>'),
        );
    }

    #[Test]
    public function theInstalledHtmlSanitizerIsPatched(): void
    {
        self::assertTrue(ContentSanitizer::isPatchedLibrary());
    }
}
