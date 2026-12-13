<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Telemetry;

use Gaia\Libraries\Telemetry\RequestLogRecorder;
use Phalcon\Logger\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * One http.request info line per request, with the route pattern, status and duration.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RequestLogRecorderTest extends TestCase
{
    public function testWritesOneInfoLineWithTheRequestFields()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with('http.request', [
                'event' => 'http.request',
                'method' => 'GET',
                'route' => '/api/v1/{controller}/{id}',
                'status' => 200,
                'duration_ms' => 123.5,
            ]);

        $recorder = new RequestLogRecorder($logger, 1000.0);
        $recorder->record('get', '/api/v1/{controller}/{id}', 200, 1000.1235);
        $recorder->record('get', '/api/v1/{controller}/{id}', 200, 1000.5);
    }

    public function testAnUnmatchedRouteIsNamedSo()
    {
        $recorder = new RequestLogRecorder($this->createMock(LoggerInterface::class), 10.0);

        $line = $recorder->line('POST', null, 404, 10.002);

        $this->assertSame(RequestLogRecorder::UNMATCHED, $line['route']);
        $this->assertSame(404, $line['status']);
        $this->assertSame(2.0, $line['duration_ms']);
    }

    public function testDurationIsNeverNegative()
    {
        $recorder = new RequestLogRecorder($this->createMock(LoggerInterface::class), 10.0);

        $this->assertSame(0.0, $recorder->line('GET', '/x', 200, 9.0)['duration_ms']);
    }
}
