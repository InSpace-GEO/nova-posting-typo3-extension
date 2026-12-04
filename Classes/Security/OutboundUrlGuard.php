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

    /** The NOVA service URL as entered on the connection screen. */
    public function assertServiceUrl(string $url): void
    {
        $this->parts($url, 'The NOVA service URL');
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
        if ($ips === []) {
            throw new \InvalidArgumentException(sprintf('%s has a host name that does not resolve.', $what));
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new \InvalidArgumentException(sprintf('%s points to an internal network address.', $what));
            }
        }
        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        // IPv4-mapped IPv6 (::ffff:10.0.0.1) is judged by its IPv4 part.
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m) === 1) {
            $ip = $m[1];
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        // Ranges PHP's flags do not cover on every version: shared/CGNAT, IPv6 unique-local and link-local.
        foreach (['100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15', 'fc00::/7', 'fe80::/10', '::/128', '::1/128'] as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return false;
            }
        }
        return true;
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
