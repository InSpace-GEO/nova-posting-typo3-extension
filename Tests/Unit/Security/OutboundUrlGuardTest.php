<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Tests\Unit\Security;

use InSpace\NovaPublishing\Security\OutboundUrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OutboundUrlGuardTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function internalAddresses(): iterable
    {
        foreach (['127.0.0.1', '10.1.2.3', '172.16.0.5', '192.168.1.10', '169.254.169.254', '100.64.0.1', '0.0.0.0',
                  '::1', '::', 'fd00::1', 'fe80::1', '::ffff:10.0.0.1', '::ffff:127.0.0.1'] as $ip) {
            yield $ip => [$ip];
        }
    }

    #[Test]
    #[DataProvider('internalAddresses')]
    public function internalAddressesAreNotPublic(string $ip): void
    {
        self::assertFalse(OutboundUrlGuard::isPublicIp($ip));
    }

    #[Test]
    public function publicAddressesArePublic(): void
    {
        foreach (['8.8.8.8', '78.46.100.170', '2001:4860:4860::8888'] as $ip) {
            self::assertTrue(OutboundUrlGuard::isPublicIp($ip), $ip);
        }
    }

    #[Test]
    #[DataProvider('internalAddresses')]
    public function refusesUrlsOnInternalAddresses(string $ip): void
    {
        $host = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $this->expectException(\InvalidArgumentException::class);
        (new OutboundUrlGuard(false))->resolve('https://' . $host . '/image.png');
    }

    #[Test]
    public function resolvesAPublicIpLiteralAndKeepsItForPinning(): void
    {
        $target = (new OutboundUrlGuard(false))->resolve('https://8.8.8.8:8443/a.png');
        self::assertSame(['scheme' => 'https', 'host' => '8.8.8.8', 'port' => 8443, 'ip' => '8.8.8.8'], $target);
    }

    /** @return iterable<string, array{string}> */
    public static function badServiceUrls(): iterable
    {
        yield 'plain http' => ['http://posting.example.com'];
        yield 'no scheme' => ['posting.example.com'];
        yield 'other scheme' => ['ftp://posting.example.com'];
        yield 'user info' => ['https://user:pass@posting.example.com'];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('badServiceUrls')]
    public function refusesUnsafeServiceUrls(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new OutboundUrlGuard(false))->assertServiceUrl($url);
    }

    #[Test]
    public function acceptsAnHttpsServiceUrl(): void
    {
        (new OutboundUrlGuard(false))->assertServiceUrl('https://posting.example.com');
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function localTestSetupsMayUsePlainHttpOnInternalHosts(): void
    {
        $guard = new OutboundUrlGuard(true);
        $guard->assertServiceUrl('http://fake-nova:4010');
        self::assertSame('', $guard->resolve('http://fake-nova:4010/img.png')['ip']);
    }
}
