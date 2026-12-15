<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\Http\DestinationPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which addresses and hosts a connector may reach: the blocked IPv4 and IPv6 ranges and the allowlist mode.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DestinationPolicyTest extends TestCase
{
    /**
     * @return array
     */
    public static function blockedAddresses()
    {
        return [
            'loopback' => ['127.0.0.1'],
            'loopback range' => ['127.255.0.9'],
            'unspecified' => ['0.0.0.0'],
            'private 10' => ['10.1.2.3'],
            'private 172.16' => ['172.16.0.1'],
            'private 172.31' => ['172.31.255.255'],
            'private 192.168' => ['192.168.1.10'],
            'link-local' => ['169.254.1.1'],
            'cloud metadata' => ['169.254.169.254'],
            'cgnat' => ['100.64.0.1'],
            'alibaba metadata' => ['100.100.100.200'],
            'multicast' => ['224.0.0.1'],
            'broadcast' => ['255.255.255.255'],
            'ipv6 loopback' => ['::1'],
            'ipv6 loopback bracketed' => ['[::1]'],
            'ipv6 unspecified' => ['::'],
            'ipv6 link-local' => ['fe80::1'],
            'ipv6 unique local' => ['fc00::1'],
            'aws ipv6 metadata' => ['fd00:ec2::254'],
            'ipv6 multicast' => ['ff02::1'],
            'ipv4-mapped loopback' => ['::ffff:127.0.0.1'],
            'ipv4-mapped metadata' => ['::ffff:169.254.169.254'],
            'nat64 metadata' => ['64:ff9b::a9fe:a9fe'],
            '6to4 private' => ['2002:0a00:0001::1'],
            'local-use nat64' => ['64:ff9b:1::1'],
            'ipv6 documentation 3fff' => ['3fff::1'],
            'srv6 sid' => ['5f00::1'],
            'not an address' => ['localhost'],
        ];
    }

    #[DataProvider('blockedAddresses')]
    public function testBlocksAddress($ip)
    {
        $this->assertTrue((new DestinationPolicy())->blocksAddress($ip));
    }

    /**
     * @return array
     */
    public static function publicAddresses()
    {
        return [
            'public v4' => ['140.82.112.3'],
            'next to 172.16/12' => ['172.32.0.1'],
            'next to cgnat' => ['100.128.0.1'],
            'public v6' => ['2606:4700:4700::1111'],
            'ipv4-mapped public' => ['::ffff:140.82.112.3'],
        ];
    }

    #[DataProvider('publicAddresses')]
    public function testAllowsPublicAddress($ip)
    {
        $this->assertFalse((new DestinationPolicy())->blocksAddress($ip));
    }

    public function testWithoutAllowlistAnyHostIsAllowed()
    {
        $policy = DestinationPolicy::fromList('');

        $this->assertFalse($policy->hasAllowlist());
        $this->assertTrue($policy->allowsHost('anything.example'));
    }

    public function testAllowlistAllowsOnlyListedHosts()
    {
        $policy = DestinationPolicy::fromList(' api.github.com , *.atlassian.net ');

        $this->assertTrue($policy->hasAllowlist());
        $this->assertTrue($policy->allowsHost('api.github.com'));
        $this->assertTrue($policy->allowsHost('API.GitHub.com.'));
        $this->assertTrue($policy->allowsHost('acme.atlassian.net'));
        $this->assertFalse($policy->allowsHost('atlassian.net'));
        $this->assertFalse($policy->allowsHost('evilatlassian.net'));
        $this->assertFalse($policy->allowsHost('github.com'));
        $this->assertFalse($policy->allowsHost('api.github.com.evil.test'));
    }
}
