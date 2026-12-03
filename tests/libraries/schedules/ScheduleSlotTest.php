<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Schedules;

use Gaia\Libraries\Schedules\ScheduleSlot;
use PHPUnit\Framework\TestCase;

/**
 * Tests reading a tick's slot and checking it against an interval (Schedules D-001).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleSlotTest extends TestCase
{
    /**
     * @return string[][] value, the slot in UTC
     */
    public static function validSlots(): array
    {
        return [
            'Z' => ['2026-12-03T10:00:00Z', '2026-12-03 10:00:00'],
            'milliseconds' => ['2026-12-03T10:00:00.000Z', '2026-12-03 10:00:00'],
            'offset' => ['2026-12-03T15:00:00+05:00', '2026-12-03 10:00:00'],
            'offset without colon' => ['2026-12-03T05:00:00-0500', '2026-12-03 10:00:00'],
            'no offset is UTC' => ['2026-12-03 10:00:00', '2026-12-03 10:00:00'],
        ];
    }

    /**
     * @dataProvider validSlots
     * @param string $value
     * @param string $utc
     * @return void
     */
    public function testAValidSlotIsReadInUtc($value, $utc)
    {
        $slot = ScheduleSlot::parse($value);

        $this->assertNotNull($slot);
        $this->assertSame($utc, $slot->format(ScheduleSlot::STORAGE_FORMAT));
        $this->assertSame('UTC', $slot->getTimezone()->getName());
    }

    /**
     * @return array[] value
     */
    public static function invalidSlots(): array
    {
        return [
            'words' => ['tomorrow'],
            'date only' => ['2026-12-03'],
            'impossible date' => ['2026-02-30T10:00:00Z'],
            'impossible hour' => ['2026-12-03T24:00:00Z'],
            'timestamp' => [1764756000],
            'null' => [null],
            'trailing text' => ['2026-12-03T10:00:00Z; drop'],
            'trailing newline' => ["2026-12-03T10:00:00Z\n"],
        ];
    }

    /**
     * @dataProvider invalidSlots
     * @param mixed $value
     * @return void
     */
    public function testAnInvalidSlotIsNotRead($value)
    {
        $this->assertNull(ScheduleSlot::parse($value));
    }

    /**
     * @return void
     */
    public function testASlotIsOnTheIntervalOnlyAtWholeMultiplesSinceTheEpoch()
    {
        $this->assertTrue(ScheduleSlot::isOnInterval(ScheduleSlot::parse('2026-12-03T10:00:00Z'), 3600));
        $this->assertTrue(ScheduleSlot::isOnInterval(ScheduleSlot::parse('2026-12-03T10:30:00Z'), 1800));
        $this->assertFalse(ScheduleSlot::isOnInterval(ScheduleSlot::parse('2026-12-03T10:30:00Z'), 3600));
        $this->assertFalse(ScheduleSlot::isOnInterval(ScheduleSlot::parse('2026-12-03T10:00:01Z'), 3600));
        $this->assertFalse(ScheduleSlot::isOnInterval(ScheduleSlot::parse('2026-12-03T10:00:00.500Z'), 3600));
    }
}
