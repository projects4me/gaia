<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\TimerDuration;
use Gaia\Libraries\Workflows\WorkflowStepException;
use Gaia\Libraries\Workflows\WorkflowTimer;
use PHPUnit\Framework\TestCase;

/**
 * When a timer step's time comes (Clock D-007): a delay's duration from now, a wait_until's resolved date in UTC.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowTimerTest extends TestCase
{
    /**
     * @return void
     */
    public function testADelayEndsItsDurationAfterNow()
    {
        $this->assertSame('2026-12-14 10:15:00', $this->dueAt('delay', ['duration' => 'PT15M']));
        $this->assertSame('2026-12-16 10:00:00', $this->dueAt('delay', ['duration' => 'P2D']));
    }

    /**
     * @return void
     */
    public function testADelayOverTheMaximumFailsTheStep()
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('config.duration must not be longer than 365 days.');

        $this->dueAt('delay', ['duration' => 'P366D']);
    }

    /**
     * A year or a month is measured at its longest, whatever the day, so a save and a later step agree.
     *
     * @return void
     */
    public function testAYearIsMeasuredAtItsLongest()
    {
        $this->assertSame('must not be longer than 365 days.', TimerDuration::error('P1Y', 365));
        $this->assertNull(TimerDuration::error('P1Y', 366));
        $this->assertNull(TimerDuration::error('P11M', 365));
        $this->assertSame('must be longer than zero.', TimerDuration::error('PT0S', 365));
    }

    /**
     * @dataProvider untilValues
     * @param string $until
     * @param string $expected
     * @return void
     */
    public function testAWaitUntilResolvesToAUtcDateAndTime(string $until, string $expected)
    {
        $this->assertSame($expected, $this->dueAt('wait_until', ['until' => $until]));
    }

    /**
     * @return array[]
     */
    public static function untilValues()
    {
        return [
            'a record date' => ['{issue.endDate}', '2026-12-20 09:30:00'],
            'a date alone is midnight UTC' => ['{issue.startDate}', '2026-12-18 00:00:00'],
            'an offset is converted' => ['2026-12-20T11:30:00+02:00', '2026-12-20 09:30:00'],
            'Z is UTC' => ['2026-12-20T09:30:00Z', '2026-12-20 09:30:00'],
        ];
    }

    /**
     * @dataProvider unresolvedValues
     * @param string $until
     * @return void
     */
    public function testAWaitUntilThatDoesNotResolveToADateFailsTheStep(string $until)
    {
        $this->expectException(WorkflowStepException::class);
        $this->expectExceptionMessage('did not resolve to a date and time');

        $this->dueAt('wait_until', ['until' => $until]);
    }

    /**
     * @return array[]
     */
    public static function unresolvedValues()
    {
        return [
            'a missing field' => ['{issue.missing}'],
            'not a date' => ['{issue.subject}'],
            'a relative phrase' => ['tomorrow'],
            'a day out of range' => ['2026-02-30'],
        ];
    }

    /**
     * @param string $kind
     * @param array  $config
     * @return string
     */
    private function dueAt(string $kind, array $config): string
    {
        $values = ['issue' => ['endDate' => '2026-12-20 09:30:00', 'startDate' => '2026-12-18', 'subject' => 'Ship it']];
        $now = new \DateTimeImmutable('2026-12-14 10:00:00', new \DateTimeZone('UTC'));

        return (new WorkflowTimer(new ExpressionResolver(), 365))->dueAt($kind, $config, $values, $now)->format('Y-m-d H:i:s');
    }
}
