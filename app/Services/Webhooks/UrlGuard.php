<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use InvalidArgumentException;

/**
 * Where the platform is allowed to send or fetch from (webhooks and HTTPS import sources). A person who sets up a webhook or a source chooses an address, so the
 * address is the attack: it could point at the host's own services, a cloud metadata address or another machine on the private network. The rules:
 *
 *  - https only, a name (never an IP address), no user name or password in it, port 443 or 8443;
 *  - the name must resolve, and EVERY address it resolves to must be public (not private, loopback, link-local, reserved, shared-address or a mapped form of those);
 *  - the connection is then made to the address that was checked (pinResolve), so the name cannot be changed to a private address between the check and the call
 *    (DNS rebinding);
 *  - redirects are never followed (the caller sets that).
 */
class UrlGuard
{
    private const BLOCKED_SUFFIXES = ['.local', '.internal', '.localdomain', '.lan', '.home', '.corp', '.intranet'];

    /** @throws InvalidArgumentException with a sentence the person can act on */
    public function validateShape(string $url): array
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || blank($parts['host'] ?? null)) {
            throw new InvalidArgumentException('The address must be a full https:// address.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('The address must not contain a user name or password.');
        }

        $host = strtolower((string) $parts['host']);

        if (filter_var($host, FILTER_VALIDATE_IP) !== false || str_starts_with($host, '[') || ! str_contains($host, '.')) {
            throw new InvalidArgumentException('Use a host name, not an IP address or a name without a domain.');
        }

        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw new InvalidArgumentException('That host name is for a private network, which is not allowed.');
            }
        }

        $port = (int) ($parts['port'] ?? 443);

        if (! in_array($port, [443, 8443], true)) {
            throw new InvalidArgumentException('Only port 443 or 8443 is allowed.');
        }

        if (strlen($url) > 500) {
            throw new InvalidArgumentException('The address is too long.');
        }

        return ['host' => $host, 'port' => $port];
    }

    /**
     * Check the address and return what the connection must be pinned to.
     *
     * @return array{host: string, port: int, ip: string, resolve: list<string>}
     *
     * @throws InvalidArgumentException
     */
    public function assertSafe(string $url): array
    {
        ['host' => $host, 'port' => $port] = $this->validateShape($url);
        $ips = $this->publicAddresses($host);

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0], 'resolve' => ["{$host}:{$port}:{$ips[0]}"]];
    }

    /**
     * The addresses of a host name, every one of which is public (for connections that are not https, such as SFTP).
     *
     * @return non-empty-list<string>
     *
     * @throws InvalidArgumentException
     */
    public function publicAddresses(string $host): array
    {
        $host = strtolower(trim($host));

        if (filter_var($host, FILTER_VALIDATE_IP) !== false || ! str_contains($host, '.') || preg_match('/^[a-z0-9.-]{3,190}$/', $host) !== 1) {
            throw new InvalidArgumentException('Use a host name, not an IP address or a name without a domain.');
        }

        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw new InvalidArgumentException('That host name is for a private network, which is not allowed.');
            }
        }

        $ips = $this->resolve($host);

        if ($ips === []) {
            throw new InvalidArgumentException('That host name does not resolve.');
        }

        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new InvalidArgumentException('That host name points at a private or reserved address, which is not allowed.');
            }
        }

        return $ips;
    }

    /** @return list<string> every address the name resolves to (overridden in tests) */
    protected function resolve(string $host): array
    {
        $ips = [];

        foreach ((@dns_get_record($host, DNS_A | DNS_AAAA) ?: []) as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }

        return array_values(array_unique(array_filter($ips)));
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // IPv4 written inside IPv6 (::ffff:10.0.0.1) is judged as the IPv4 address.
        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return self::isPublic(substr($ip, 7));
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);

            // Shared address space (carrier-grade NAT) 100.64.0.0/10 is not covered by PHP's private or reserved flags.
            if ($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255')) {
                return false;
            }
        } else {
            $packed = (string) inet_pton($ip);
            $hex = bin2hex($packed);

            // IPv4 carried inside IPv6 is judged as the IPv4 address it carries (EA review F6): IPv4-mapped in hex form (::ffff:a00:1), the NAT64 well-known prefix
            // 64:ff9b::/96 (the IPv4 is the last four bytes) and 6to4 2002::/16 (the IPv4 is bytes 3 to 6). The NAT64 local-use prefix 64:ff9b:1::/48 and Teredo 2001::/32
            // can hide any address and are never public. A literal `::` form with an IPv4 tail (IPv4-compatible, ::/96) is refused as well.
            if (str_starts_with($hex, '00000000000000000000ffff') || str_starts_with($hex, '0064ff9b0000000000000000')) {
                return self::isPublic(inet_ntop(substr($packed, 12, 4)) ?: '0.0.0.0');
            }

            if (str_starts_with($hex, '2002')) {
                return self::isPublic(inet_ntop(substr($packed, 2, 4)) ?: '0.0.0.0');
            }

            if (str_starts_with($hex, '0064ff9b0001') || str_starts_with($hex, '20010000') || str_starts_with($hex, '000000000000000000000000')) {
                return false;
            }

            // Unique local fc00::/7, link-local fe80::/10, and the documentation range 2001:db8::/32.
            if ((ord($packed[0]) & 0xFE) === 0xFC || (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80) || str_starts_with(bin2hex($packed), '20010db8')) {
                return false;
            }
        }

        return true;
    }
}
