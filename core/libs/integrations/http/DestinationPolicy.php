<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Http;

/**
 * Which destinations a connector may reach (SSRF protection, PP-014).
 *
 * An address is blocked when it is loopback, private, link-local (which holds the 169.254.169.254 cloud metadata
 * address), CGNAT, unspecified, multicast, reserved or a documentation range, in IPv4 or IPv6. An IPv6 address that
 * carries an IPv4 one (IPv4-mapped, IPv4-compatible, NAT64, 6to4) is judged by the IPv4 address it carries.
 *
 * In allowlist mode (the installation lists hosts) only a listed host may be reached; `*.example.com` matches any
 * subdomain of example.com. A listed host is still refused at a blocked address.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Http
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class DestinationPolicy
{
    /**
     * Blocked IPv4 ranges.
     */
    private const BLOCKED_V4 = [
        '0.0.0.0/8',          // "this network", unspecified
        '10.0.0.0/8',         // private
        '100.64.0.0/10',      // CGNAT (also Alibaba's 100.100.100.200 metadata)
        '127.0.0.0/8',        // loopback
        '169.254.0.0/16',     // link-local, cloud metadata 169.254.169.254
        '172.16.0.0/12',      // private
        '192.0.0.0/24',       // IETF protocol assignments
        '192.0.2.0/24',       // documentation
        '192.88.99.0/24',     // 6to4 relay anycast
        '192.168.0.0/16',     // private
        '198.18.0.0/15',      // benchmarking
        '198.51.100.0/24',    // documentation
        '203.0.113.0/24',     // documentation
        '224.0.0.0/4',        // multicast
        '240.0.0.0/4',        // reserved, broadcast
    ];

    /**
     * Blocked IPv6 ranges (IPv6 forms that carry an IPv4 address are unwrapped first, see embeddedV4()).
     */
    private const BLOCKED_V6 = [
        '::/128',             // unspecified
        '::1/128',            // loopback
        '100::/64',           // discard
        '2001::/23',          // IETF protocol assignments (Teredo, ORCHID, ...)
        '2001:db8::/32',      // documentation
        '3fff::/20',          // documentation
        '5f00::/16',          // SRv6 SIDs
        '64:ff9b:1::/48',     // local-use NAT64
        'fc00::/7',           // unique local (AWS metadata fd00:ec2::254)
        'fe80::/10',          // link-local
        'fec0::/10',          // site-local (deprecated)
        'ff00::/8',           // multicast
    ];

    /**
     * @var string[] lowercase host patterns; empty means any host
     */
    private $allowedHosts;

    /**
     * @param string[] $allowedHosts the allowlist; empty turns allowlist mode off
     */
    public function __construct(array $allowedHosts = [])
    {
        $hosts = [];
        foreach ($allowedHosts as $host) {
            $host = strtolower(trim((string) $host));
            if ($host !== '') {
                $hosts[] = rtrim($host, '.');
            }
        }
        $this->allowedHosts = array_values(array_unique($hosts));
    }

    /**
     * A policy from the installation's comma-separated allowlist.
     *
     * @param  string $allowedHosts e.g. "api.github.com, *.atlassian.net"
     * @return DestinationPolicy
     */
    public static function fromList(string $allowedHosts): DestinationPolicy
    {
        return new self(explode(',', $allowedHosts));
    }

    /**
     * Whether allowlist mode is on.
     *
     * @return bool
     */
    public function hasAllowlist(): bool
    {
        return $this->allowedHosts !== [];
    }

    /**
     * Whether the host may be reached by name: always without an allowlist, else only when it is listed.
     *
     * @param  string $host
     * @return bool
     */
    public function allowsHost(string $host): bool
    {
        if (!$this->hasAllowlist()) {
            return true;
        }
        $host = rtrim(strtolower(trim($host, '[]')), '.');
        foreach ($this->allowedHosts as $pattern) {
            if (strpos($pattern, '*.') === 0) {
                $suffix = substr($pattern, 1);
                if (strlen($host) > strlen($suffix) && substr($host, -strlen($suffix)) === $suffix) {
                    return true;
                }
            } elseif ($host === $pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an IP address must not be reached. Anything that is not a valid IP address is blocked.
     *
     * @param  string $ip an IPv4 or IPv6 address, IPv6 with or without brackets
     * @return bool
     */
    public function blocksAddress(string $ip): bool
    {
        $packed = @inet_pton(trim($ip, '[]'));
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 16) {
            $v4 = self::embeddedV4($packed);
            if ($v4 !== null) {
                return self::inRanges($v4, self::BLOCKED_V4);
            }

            return self::inRanges($packed, self::BLOCKED_V6);
        }

        return self::inRanges($packed, self::BLOCKED_V4);
    }

    /**
     * The IPv4 address an IPv6 address carries, packed: IPv4-mapped (::ffff:a.b.c.d), IPv4-compatible (::a.b.c.d),
     * NAT64 (64:ff9b::a.b.c.d) and 6to4 (2002:aabb:ccdd::). Null for any other IPv6 address.
     *
     * @param  string $packed 16 bytes
     * @return string|null 4 bytes
     */
    private static function embeddedV4(string $packed): ?string
    {
        $prefix12 = substr($packed, 0, 12);
        if ($prefix12 === str_repeat("\0", 10) . "\xff\xff") {
            return substr($packed, 12);
        }
        if ($prefix12 === str_repeat("\0", 12) && substr($packed, 12) !== "\0\0\0\0" && substr($packed, 12) !== "\0\0\0\1") {
            return substr($packed, 12);
        }
        if ($prefix12 === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
            return substr($packed, 12);
        }
        if (substr($packed, 0, 2) === "\x20\x02") {
            return substr($packed, 2, 4);
        }

        return null;
    }

    /**
     * Whether a packed address falls in one of the CIDR ranges of its family.
     *
     * @param  string   $packed
     * @param  string[] $ranges
     * @return bool
     */
    private static function inRanges(string $packed, array $ranges): bool
    {
        foreach ($ranges as $range) {
            list($network, $bits) = explode('/', $range);
            $networkPacked = inet_pton($network);
            if (strlen($networkPacked) !== strlen($packed)) {
                continue;
            }
            $bits = (int) $bits;
            $wholeBytes = intdiv($bits, 8);
            if (substr($packed, 0, $wholeBytes) !== substr($networkPacked, 0, $wholeBytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xff << (8 - $rest)) & 0xff;
            if ((ord($packed[$wholeBytes]) & $mask) === (ord($networkPacked[$wholeBytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
