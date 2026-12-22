<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Delivery;

use InSpace\NovaPublishing\Delivery\ImageImporter;
use InSpace\NovaPublishing\Delivery\NativeWriteFailed;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ImageTypeTest extends TestCase
{
    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private string $file;

    protected function setUp(): void
    {
        $this->file = (string)tempnam(sys_get_temp_dir(), 'nova_test_');
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] = 'gif,jpg,jpeg,png,webp';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    #[Test]
    public function acceptsARealImageOfTheDeclaredType(): void
    {
        file_put_contents($this->file, base64_decode(self::PNG_1X1));
        self::assertSame('image/png', ImageImporter::sniffedType($this->file, 'image/png'));
    }

    #[Test]
    public function refusesMarkupDeclaredAsAnImage(): void
    {
        file_put_contents($this->file, '<html><script>alert(1)</script></html>');
        $this->expectException(NativeWriteFailed::class);
        ImageImporter::sniffedType($this->file, 'image/png');
    }

    #[Test]
    public function usesTheRealTypeOfAMislabelledImage(): void
    {
        file_put_contents($this->file, base64_decode(self::PNG_1X1));
        self::assertSame('image/png', ImageImporter::sniffedType($this->file, 'image/jpeg'));
    }

    #[Test]
    public function refusesATypeTheSiteDoesNotAccept(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] = 'gif,jpg,jpeg';
        file_put_contents($this->file, base64_decode(self::PNG_1X1));
        $this->expectException(NativeWriteFailed::class);
        ImageImporter::sniffedType($this->file, 'image/png');
    }
}
