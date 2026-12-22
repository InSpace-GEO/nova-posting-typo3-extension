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
                  '::1', '::', 'fd00::1', 'fe80::1', '::ffff:10.0.0.1', '::ffff:127.0.0.1',
                  // The same in hex notation (PHP 8.2's filter flags miss these), and IPv4 carried in IPv6.
                  '::ffff:7f00:1', '::ffff:a00:1', '::ffff:a9fe:a9fe', '0:0:0:0:0:ffff:7f00:1', '64:ff9b::a00:1', '64:ff9b::7f00:1',
                  '64:ff9b::10.0.0.1', '::a00:1', '::127.0.0.1', '2002:a00:1::', '2002:808:808::1', '2001:0:4136:e378::1',
                  '64:ff9b:1::808:808', 'fec0::1', 'ff02::1', 'not-an-ip'] as $ip) {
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
        foreach (['8.8.8.8', '78.46.100.170', '2001:4860:4860::8888', '::ffff:808:808', '64:ff9b::808:808', '2a00:1450:4001::1'] as $ip) {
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
        yield 'query' => ['https://8.8.8.8/x?'];
        yield 'query with value' => ['https://8.8.8.8:8443/any/path?x='];
        yield 'fragment' => ['https://8.8.8.8/#'];
        yield 'internal address' => ['https://10.0.0.5:8443/any/path'];
        yield 'internal address in hex' => ['https://[::ffff:a00:5]'];
        yield 'loopback' => ['https://127.0.0.1'];
    }

    #[Test]
    #[DataProvider('badServiceUrls')]
    public function refusesUnsafeServiceUrls(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new OutboundUrlGuard(false))->assertServiceUrl($url);
    }

    #[Test]
    public function acceptsAnHttpsServiceUrlOnAPublicAddressAndPinsIt(): void
    {
        $target = (new OutboundUrlGuard(false))->assertServiceUrl('https://8.8.8.8/api');
        self::assertSame('8.8.8.8', $target['ip']);
        if (function_exists('curl_exec')) {
            self::assertSame(['8.8.8.8:443:8.8.8.8'], OutboundUrlGuard::pinOptions($target)['curl'][CURLOPT_RESOLVE]);
        }
    }

    #[Test]
    public function localTestSetupsMayUsePlainHttpOnInternalHosts(): void
    {
        $guard = new OutboundUrlGuard(true);
        $guard->assertServiceUrl('http://fake-nova:4010');
        self::assertSame([], OutboundUrlGuard::pinOptions($guard->resolve('http://fake-nova:4010')));
        self::assertSame('', $guard->resolve('http://fake-nova:4010/img.png')['ip']);
    }
}
