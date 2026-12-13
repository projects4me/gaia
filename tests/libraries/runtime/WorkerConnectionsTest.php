<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\WorkerConnections;
use Phalcon\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for WorkerConnections: a worker's connections stay within its budget.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerConnectionsTest extends TestCase
{
    /**
     * The control and work connections are opened once each, from their own factories, and closed together.
     *
     * @return void
     */
    public function testOpensEachConnectionOnce()
    {
        $control = $this->createMock(AdapterInterface::class);
        $work = $this->createMock(AdapterInterface::class);
        $control->expects($this->once())->method('close');
        $work->expects($this->once())->method('close');
        $connections = new WorkerConnections(2, function () use ($control) {
            return $control;
        }, function () use ($work) {
            return $work;
        });

        $this->assertSame($control, $connections->control());
        $this->assertSame($control, $connections->control());
        $this->assertSame($work, $connections->work());
        $this->assertSame(2, $connections->opened());
        $connections->close();
    }

    /**
     * A connection past the limit is refused.
     *
     * @return void
     */
    public function testRefusesAConnectionPastTheLimit()
    {
        $open = function () {
            return $this->createMock(AdapterInterface::class);
        };
        $connections = new WorkerConnections(1, $open, $open);
        $connections->control();

        $this->expectException(\OverflowException::class);
        $connections->work();
    }

    /**
     * The work connection is refused when it is the control connection (a shared `db` service).
     *
     * @return void
     */
    public function testRefusesTheSameConnectionForControlAndWork()
    {
        $db = $this->createMock(AdapterInterface::class);
        $open = function () use ($db) {
            return $db;
        };
        $connections = new WorkerConnections(2, $open, $open);
        $connections->control();

        $this->expectException(\LogicException::class);
        $connections->work();
    }
}
