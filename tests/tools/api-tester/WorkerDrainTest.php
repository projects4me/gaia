<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Tools\ApiTester;

use ApiTester\WorkerDrain;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for a case's `drain` lanes: the worker drain command it runs and
 * the failures it reports (Runtime D-009).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerDrainTest extends TestCase
{
    /**
     * @var array[] Commands run.
     */
    private $commands = [];

    public function testItDrainsTheLanesThroughGaiasCli()
    {
        $this->assertSame([], $this->drain(0)->run(['dispatcher', 'internal']));

        $this->assertSame([['php', '/srv/gaia/cli.php', 'worker', 'drain', '--lanes=dispatcher,internal']], $this->commands);
    }

    public function testAFailedDrainFailsTheCase()
    {
        $failures = $this->drain(1, 'no such lane')->run(['dispatcher']);

        $this->assertSame(['worker drain failed (exit 1): no such lane'], $failures);
    }

    public function testMalformedLanesAreRefusedWithoutRunningAnything()
    {
        $this->assertSame(['drain must be a non-empty list of lanes'], $this->drain(0)->run('dispatcher'));
        $this->assertSame(['drain must be a non-empty list of lanes'], $this->drain(0)->run([]));
        $this->assertSame(['drain: invalid lane "a;b"'], $this->drain(0)->run(['a;b']));
        $this->assertSame([], $this->commands);
    }

    /**
     * @param  int    $code
     * @param  string $output
     * @return WorkerDrain
     */
    private function drain($code, $output = '')
    {
        return new WorkerDrain('/srv/gaia', function (array $command) use ($code, $output) {
            $this->commands[] = $command;

            return [$code, $output];
        });
    }
}
