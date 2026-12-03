<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Schedules;

use Gaia\Libraries\Schedules\ScheduleDispatcher;
use Gaia\Libraries\Schedules\ScheduleHandler;
use Gaia\Libraries\Schedules\ScheduleRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Tests the schedule dispatcher (Schedules D-001).
 *
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleDispatcherTest extends TestCase
{
    protected function setUp(): void
    {
        RecordingScheduleHandler::$runs = [];
        ThrowingScheduleHandler::$runs = 0;
    }

    public function testTheRegisteredHandlerRunsOnceAndTheTickIsDone()
    {
        $dispatcher = $this->dispatcher(RecordingScheduleHandler::class);

        $this->assertSame('done', $dispatcher->dispatch('a.b', $this->slot()));
        $this->assertCount(1, RecordingScheduleHandler::$runs);
        $this->assertEquals($this->slot(), RecordingScheduleHandler::$runs[0][0]);
    }

    public function testTheHandlerGetsTheConfiguredDeadline()
    {
        $dispatcher = $this->dispatcher(RecordingScheduleHandler::class, 7);
        $before = time();
        $dispatcher->dispatch('a.b', $this->slot());
        $after = time();

        $deadline = RecordingScheduleHandler::$runs[0][1]->getTimestamp();
        $this->assertGreaterThanOrEqual($before + 7, $deadline);
        $this->assertLessThanOrEqual($after + 7, $deadline);
    }

    public function testTheDefaultDeadlineIsTwentySeconds()
    {
        $this->assertSame(20, ScheduleDispatcher::DEFAULT_DEADLINE_SECONDS);
        $before = time();
        $this->dispatcher(RecordingScheduleHandler::class, 0)->dispatch('a.b', $this->slot());

        $deadline = RecordingScheduleHandler::$runs[0][1]->getTimestamp();
        $this->assertGreaterThanOrEqual($before + 20, $deadline);
        $this->assertLessThanOrEqual(time() + 20, $deadline);
    }

    public function testAnExceptionFailsTheTickAndIsLoggedWithoutPropagating()
    {
        $logger = new class {
            public $lines = [];

            public function error($line)
            {
                $this->lines[] = $line;
            }
        };
        $dispatcher = $this->dispatcher(ThrowingScheduleHandler::class, 5, $logger);

        $this->assertSame('failed', $dispatcher->dispatch('a.b', $this->slot()));
        $this->assertSame(1, ThrowingScheduleHandler::$runs);
        $this->assertCount(1, $logger->lines);
        $this->assertStringContainsString('a.b', $logger->lines[0]);
        $this->assertStringContainsString('2026-12-03T10:00:00', $logger->lines[0]);
        $this->assertStringContainsString('RuntimeException', $logger->lines[0]);
        $this->assertStringNotContainsString('secret detail', $logger->lines[0]);
    }

    public function testAClassThatIsNotAHandlerFailsTheTick()
    {
        $this->assertSame('failed', $this->dispatcher(\stdClass::class, 5, $this->quietLogger())->dispatch('a.b', $this->slot()));
        $this->assertSame('failed', $this->dispatcher('No\\Such\\Handler', 5, $this->quietLogger())->dispatch('a.b', $this->slot()));
    }

    public function testAScheduleWithoutAHandlerIsDone()
    {
        $dispatcher = new ScheduleDispatcher(new ScheduleRegistry(['a.b' => ['interval' => 60]]));

        $this->assertSame('done', $dispatcher->dispatch('a.b', $this->slot()));
    }

    private function quietLogger()
    {
        return new class {
            public function error($line)
            {
            }
        };
    }

    private function dispatcher($handler, int $seconds = 20, $logger = null): ScheduleDispatcher
    {
        $registry = new ScheduleRegistry(['a.b' => ['interval' => 60, 'handler' => $handler]]);

        return new ScheduleDispatcher($registry, $seconds, $logger);
    }

    private function slot(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-03T10:00:00Z');
    }
}

class RecordingScheduleHandler implements ScheduleHandler
{
    public static $runs = [];

    public function run(\DateTimeImmutable $slot, \DateTimeImmutable $deadline): array
    {
        self::$runs[] = [$slot, $deadline];

        return ['seen' => 1];
    }
}

class ThrowingScheduleHandler implements ScheduleHandler
{
    public static $runs = 0;

    public function run(\DateTimeImmutable $slot, \DateTimeImmutable $deadline): array
    {
        self::$runs++;
        throw new \RuntimeException('secret detail');
    }
}
