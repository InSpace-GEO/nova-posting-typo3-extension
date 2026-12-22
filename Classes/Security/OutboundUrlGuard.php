<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Security;

/**
 * Checks URLs the extension calls out to: the NOVA service URL (it carries the API token) and
 * delivered image URLs (they come from NOVA content).
 *
 * Rules: https only, no user info, and the host must resolve to public addresses only, so a
 * delivery can never make the site fetch from its own network (loopback, private ranges, cloud
 * metadata at 169.254.169.254, …). resolve() returns the checked address so the caller can pin
 * the connection to it (no second DNS lookup between check and use).
 *
 * Local test setups that run NOVA in a container on plain http set the environment variable
 * NOVA_PUBLISHING_ALLOW_PRIVATE_HOSTS=1. Never set it on a real site.
 */
final class OutboundUrlGuard
{
    public const ENV_ALLOW_PRIVATE = 'NOVA_PUBLISHING_ALLOW_PRIVATE_HOSTS';

    public function __construct(private readonly bool $allowPrivate) {}

    public static function fromEnvironment(): self
    {
        return new self(getenv(self::ENV_ALLOW_PRIVATE) === '1');
    }

    /**
     * The NOVA service URL as entered on the connection screen: https, no user info, no query or
     * fragment (the API path is appended to it), and a host that resolves to public addresses only.
     *
     * @return array{scheme: string, host: string, port: int, ip: string} see resolve()
     */
    public function assertServiceUrl(string $url): array
    {
        $p = parse_url(trim($url));
        if (is_array($p) && (isset($p['query']) || isset($p['fragment']) || str_contains($url, '?') || str_contains($url, '#'))) {
            throw new \InvalidArgumentException('The NOVA service URL must not contain "?" or "#".');
        }
        return $this->resolve($url, 'The NOVA service URL');
    }

    /**
     * Guzzle options that pin the connection to the checked address, so no second DNS lookup can
     * swap in an internal one (cURL handler; TYPO3's default when ext-curl is present).
     *
     * @param array{host: string, port: int, ip: string} $target from resolve()
     * @return array<string, mixed>
     */
    public static function pinOptions(array $target): array
    {
        if ($target['ip'] === '' || !function_exists('curl_exec')) {
            return [];
        }
        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
        return ['curl' => [CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $ip]]];
    }

    /**
     * @return array{scheme: string, host: string, port: int, ip: string} the URL's parts and the
     *         public address it resolved to ('' when private hosts are allowed)
     * @throws \InvalidArgumentException when the URL may not be fetched
     */
    public function resolve(string $url, string $what = 'The URL'): array
    {
        ['scheme' => $scheme, 'host' => $host, 'port' => $port] = $this->parts($url, $what);
        if ($this->allowPrivate) {
            return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => ''];
        }
        $ips = $this->addressesOf($host);
        foreach ($ips === [] ? [''] : $ips as $ip) {
            if (!self::isPublicIp($ip)) {
                // One message for "does not resolve" and "internal": the reason must not reveal the internal network.
                throw new \InvalidArgumentException(sprintf('%s must point to a public internet address.', $what));
            }
        }
        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPublicIp(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        if (strlen($bin) === 16) {
            $embedded = self::embeddedIpv4($bin);
            if ($embedded === false) {
                return false;
            }
            if ($embedded !== null) {
                return self::isPublicIp($embedded);
            }
            $ip = (string)inet_ntop($bin);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        // Ranges PHP's flags do not cover on every version: shared/CGNAT, IPv6 unique-local and link-local.
        foreach (['0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8'] as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return false;
            }
        }
        return true;
    }

    /**
     * IPv6 forms that carry an IPv4 address, written in any notation (::ffff:7f00:1 is 127.0.0.1).
     *
     * @return string|false|null the IPv4 address to judge instead; false = never allowed; null = plain IPv6
     */
    private static function embeddedIpv4(string $bin): string|false|null
    {
        $prefix12 = substr($bin, 0, 12);
        // IPv4-mapped ::ffff:0:0/96 and NAT64 64:ff9b::/96 reach the embedded IPv4 address: judge that one.
        if ($prefix12 === str_repeat("\0", 10) . "\xff\xff" || $prefix12 === "\0\x64\xff\x9b" . str_repeat("\0", 8)) {
            return (string)inet_ntop(substr($bin, 12));
        }
        // Everything else in ::/8 (IPv4-compatible, unspecified, loopback, SIIT), 6to4 2002::/16,
        // Teredo 2001::/32 and the local-use NAT64 prefix 64:ff9b:1::/48 can tunnel to internal addresses.
        if ($bin[0] === "\0" || str_starts_with($bin, "\x20\x02") || str_starts_with($bin, "\x20\x01\0\0")
            || str_starts_with($bin, "\0\x64\xff\x9b\0\x01")) {
            return false;
        }
        return null;
    }

    /** @return array{scheme: string, host: string, port: int} */
    private function parts(string $url, string $what): array
    {
        $p = parse_url(trim($url));
        $scheme = strtolower((string)($p['scheme'] ?? ''));
        $host = strtolower(trim((string)($p['host'] ?? ''), '[]'));
        if ($host === '' || !in_array($scheme, ['https', 'http'], true)) {
            throw new \InvalidArgumentException(sprintf('%s must be a full https:// address.', $what));
        }
        if ($scheme !== 'https' && !$this->allowPrivate) {
            throw new \InvalidArgumentException(sprintf('%s must use https://.', $what));
        }
        if (isset($p['user']) || isset($p['pass'])) {
            throw new \InvalidArgumentException(sprintf('%s must not contain a user name or password.', $what));
        }
        $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }

    /** @return list<string> */
    private function addressesOf(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($ips));
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bits = (int)$bits;
        $bytes = intdiv($bits, 8);
        if (strncmp($ipBin, $netBin, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }
}
