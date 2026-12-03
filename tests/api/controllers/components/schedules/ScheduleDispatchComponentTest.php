<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Controller\Components\Schedules;

use Gaia\Libraries\Schedules\ScheduleDispatcher;
use Gaia\Libraries\Schedules\ScheduleHandler;
use Gaia\Libraries\Schedules\ScheduleRegistry;
use Gaia\MVC\REST\Controllers\Components\Schedules\ScheduleDispatchComponent;
use PHPUnit\Framework\TestCase;
use Phalcon\Events\Event;

/**
 * Tests that a persisted tick gets its handler's outcome as status.
 *
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleDispatchComponentTest extends TestCase
{
    public function testADoneHandlerMarksTheTickDoneAndSavesIt()
    {
        $tick = $this->tick();
        $this->fire($tick, OkHandler::class);

        $this->assertSame('done', $tick->status);
        $this->assertSame(1, $tick->saves);
    }

    public function testAThrowingHandlerMarksTheTickFailedWithoutThrowing()
    {
        $tick = $this->tick();
        $this->fire($tick, BadHandler::class);

        $this->assertSame('failed', $tick->status);
        $this->assertSame(1, $tick->saves);
    }

    private function tick()
    {
        return new class {
            public $name = 'a.b';
            public $slot = '2026-12-03 10:00:00';
            public $status = 'received';
            public $saves = 0;

            public function save()
            {
                $this->saves++;

                return true;
            }
        };
    }

    private function fire($tick, string $handler)
    {
        $registry = new ScheduleRegistry(['a.b' => ['interval' => 60, 'handler' => $handler]]);
        $logger = new class {
            public function error($line)
            {
            }
        };
        $component = new ScheduleDispatchComponent(new ScheduleDispatcher($registry, 5, $logger));
        $component->afterCreate(new Event('rest:afterCreate', null), null, $tick);
    }
}

class OkHandler implements ScheduleHandler
{
    public function run(\DateTimeImmutable $slot, \DateTimeImmutable $deadline): array
    {
        return [];
    }
}

class BadHandler implements ScheduleHandler
{
    public function run(\DateTimeImmutable $slot, \DateTimeImmutable $deadline): array
    {
        throw new \LogicException('boom');
    }
}
