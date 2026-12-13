<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Clock;

use Gaia\Libraries\Clock\MisfirePolicy;
use Gaia\Libraries\Clock\ScheduleOccurrences;
use Gaia\Libraries\Workflows\CronExpression;
use PHPUnit\Framework\TestCase;

/**
 * Tests next occurrences (cron in a timezone, intervals) and misfire policies.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleOccurrencesTest extends TestCase
{
    private function utc($time)
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }

    /**
     * @dataProvider cronCases
     */
    public function testCronNextOccurrence($expression, $zone, $after, $expected)
    {
        $next = ScheduleOccurrences::cron($expression, $zone)->nextAfter($this->utc($after));

        $this->assertSame($expected, $next->format('Y-m-d H:i'));
        $this->assertSame('UTC', $next->getTimezone()->getName());
    }

    public static function cronCases()
    {
        return [
            'utc daily' => ['30 9 * * *', 'UTC', '2026-11-02 09:30', '2026-11-03 09:30'],
            'karachi is UTC+5' => ['0 9 * * *', 'Asia/Karachi', '2026-11-02 00:00', '2026-11-02 04:00'],
            'karachi next day' => ['0 9 * * *', 'Asia/Karachi', '2026-11-02 04:00', '2026-11-03 04:00'],
            'seconds are passed' => ['* * * * *', 'UTC', '2026-11-02 10:00:30', '2026-11-02 10:01'],
            'month field' => ['0 0 1 3 *', 'UTC', '2026-11-02 00:00', '2027-03-01 00:00'],
            'weekday field (monday)' => ['0 8 * * 1', 'UTC', '2026-11-02 08:00', '2026-11-09 08:00'],
            'day or weekday' => ['0 0 15 * 1', 'UTC', '2026-11-02 00:00', '2026-11-09 00:00'],
            'leap day' => ['0 0 29 2 *', 'UTC', '2026-11-02 00:00', '2028-02-29 00:00'],
            // Berlin: clocks go 02:00 -> 03:00 on 2026-03-29 (01:00 UTC)
            'berlin before the gap' => ['30 2 * * *', 'Europe/Berlin', '2026-03-27 23:00', '2026-03-28 01:30'],
            'berlin gap fires at the change' => ['30 2 * * *', 'Europe/Berlin', '2026-03-28 01:30', '2026-03-29 01:00'],
            'berlin after the gap' => ['30 2 * * *', 'Europe/Berlin', '2026-03-29 01:00', '2026-03-30 00:30'],
            'berlin gap, half-hourly fires once' => ['*/30 * * * *', 'Europe/Berlin', '2026-03-29 00:30', '2026-03-29 01:00'],
            'berlin after the gap, half-hourly' => ['*/30 * * * *', 'Europe/Berlin', '2026-03-29 01:00', '2026-03-29 01:30'],
            // Berlin: clocks go 03:00 -> 02:00 on 2026-10-25 (01:00 UTC)
            'berlin repeat fires at the first 02:30' => ['30 2 * * *', 'Europe/Berlin', '2026-10-24 00:30', '2026-10-25 00:30'],
            'berlin repeat does not fire twice' => ['30 2 * * *', 'Europe/Berlin', '2026-10-25 00:30', '2026-10-26 01:30'],
            'berlin repeat, after the second 02:15' => ['30 2 * * *', 'Europe/Berlin', '2026-10-25 01:15', '2026-10-26 01:30'],
            'berlin repeat, half-hourly goes on at 03:00' => ['*/30 * * * *', 'Europe/Berlin', '2026-10-25 00:30', '2026-10-25 02:00'],
            'berlin repeat, half-hourly second pass is skipped' => ['*/30 * * * *', 'Europe/Berlin', '2026-10-25 01:00', '2026-10-25 02:00'],
        ];
    }

    /**
     * @dataProvider intervalCases
     */
    public function testIntervalIsAlignedToEpochBoundaries($seconds, $after, $expected)
    {
        $next = ScheduleOccurrences::interval($seconds)->nextAfter($this->utc($after));

        $this->assertSame($expected, $next->format('Y-m-d H:i:s'));
    }

    public static function intervalCases()
    {
        return [
            '5 s mid-slot' => [5, '2026-11-02 10:00:03', '2026-11-02 10:00:05'],
            '5 s on a boundary is strictly after' => [5, '2026-11-02 10:00:05', '2026-11-02 10:00:10'],
            '3600 s' => [3600, '2026-11-02 10:20:00', '2026-11-02 11:00:00'],
            '3600 s on the hour' => [3600, '2026-11-02 11:00:00', '2026-11-02 12:00:00'],
        ];
    }

    public function testInvalidInputsAreRefused()
    {
        foreach ([0, -5, 'x', 1.5, '99999999999999999999', 1000000000] as $seconds) {
            try {
                ScheduleOccurrences::interval($seconds);
                $this->fail('accepted ' . var_export($seconds, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        ScheduleOccurrences::cron('* * * * *', 'Mars/Olympus');
    }

    public function testNextAfterLeavesMatchesUnchanged()
    {
        $cron = new CronExpression('30 9 * * *');

        $this->assertTrue($cron->matches($this->utc('2026-11-02 09:30')));
        $this->assertFalse($cron->matches($this->utc('2026-11-02 09:31')));
    }

    /**
     * An hourly schedule whose slot 10:00 was due; the outage lasted until 13:05.
     *
     * @dataProvider misfires
     */
    public function testMisfirePolicyAfterAThreeHourOutage($policy, $max, $run, $next)
    {
        $hourly = ScheduleOccurrences::interval(3600);

        $plan = MisfirePolicy::plan($hourly, $this->utc('2026-11-02 10:00'), $this->utc('2026-11-02 13:05'), $policy, $max);

        $this->assertSame($run, array_map(function ($slot) {
            return $slot->format('H:i');
        }, $plan['run']));
        $this->assertSame($next, $plan['next']->format('H:i'));
    }

    public static function misfires()
    {
        return [
            'fire_once runs one catch-up' => ['fire_once', 100, ['10:00'], '14:00'],
            'default is fire_once' => [null, 100, ['10:00'], '14:00'],
            'fire_all runs every missed slot' => ['fire_all', 100, ['10:00', '11:00', '12:00', '13:00'], '14:00'],
            'fire_all is capped, the rest stay due' => ['fire_all', 2, ['10:00', '11:00'], '12:00'],
            'skip runs nothing late' => ['skip', 100, [], '14:00'],
        ];
    }

    public function testASlotThatIsNotLateRunsUnderEveryPolicy()
    {
        $hourly = ScheduleOccurrences::interval(3600);

        foreach (['fire_once', 'fire_all', 'skip'] as $policy) {
            $plan = MisfirePolicy::plan($hourly, $this->utc('2026-11-02 13:00'), $this->utc('2026-11-02 13:00:02'), $policy);

            $this->assertCount(1, $plan['run']);
            $this->assertSame('14:00', $plan['next']->format('H:i'));
        }
    }

    public function testUnknownPolicyIsRefused()
    {
        $this->expectException(\InvalidArgumentException::class);
        MisfirePolicy::plan(ScheduleOccurrences::interval(60), $this->utc('2026-11-02 10:00'), $this->utc('2026-11-02 10:05'), 'later');
    }
}
