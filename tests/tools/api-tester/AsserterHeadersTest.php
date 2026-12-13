<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Tools\ApiTester;

use ApiTester\Asserter;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the response header assertions: headersEqual and headersMatch.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AsserterHeadersTest extends TestCase
{
    const RAW = "HTTP/1.1 100 Continue\r\nX-Correlation-Id: stale\r\n\r\n" .
        "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nx-correlation-id: 4bf92f3577b34da6a3ce929d0e0e4736\r\n" .
        "Vary: Origin\r\nVary: Accept\r\n\r\n";

    private function check(array $expects): array
    {
        return (new Asserter())->assert($expects, ['status' => 200, 'headers' => self::RAW, 'json' => null]);
    }

    public function testHeadersEqualReadsTheFinalResponseInAnyCase(): void
    {
        $this->assertSame([], $this->check(['headersEqual' => ['X-Correlation-Id' => '4bf92f3577b34da6a3ce929d0e0e4736']]));
    }

    public function testHeadersEqualReportsAWrongOrMissingValue(): void
    {
        $this->assertSame(
            ["headersEqual: X-Correlation-Id expected 'other', got '4bf92f3577b34da6a3ce929d0e0e4736'"],
            $this->check(['headersEqual' => ['X-Correlation-Id' => 'other']])
        );
        $this->assertSame(
            ["headersEqual: X-Missing expected 'a', got no header"],
            $this->check(['headersEqual' => ['X-Missing' => 'a']])
        );
    }

    public function testHeadersMatchUsesAPattern(): void
    {
        $this->assertSame([], $this->check(['headersMatch' => ['X-Correlation-Id' => '/^[0-9a-f]{32}$/']]));
        $this->assertSame([], $this->check(['headersMatch' => ['Vary' => '/^Origin, Accept$/']]));
        $this->assertCount(1, $this->check(['headersMatch' => ['X-Correlation-Id' => '/^[0-9]+$/']]));
        $this->assertCount(1, $this->check(['headersMatch' => ['X-Missing' => '/./']]));
    }
}
