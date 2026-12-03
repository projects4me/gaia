<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Tools\GaiaDev;

use GaiaDev\Docs\SchedulesExport;
use PHPUnit\Framework\TestCase;

/**
 * Tests the docs/generated/schedules.json export of the schedule registry (Schedules D-001).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SchedulesExportTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    public function testItListsEveryScheduleSortedByNameWithItsInterval()
    {
        $schedules = json_decode((new SchedulesExport(self::ROOT))->build()['schedules.json'], true);
        $registry = require self::ROOT . '/app/metadata/schedules.php';

        $names = array_column($schedules, 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
        $this->assertSame(count($registry), count($schedules));
        foreach ($schedules as $schedule) {
            $this->assertSame(['name', 'interval', 'description'], array_keys($schedule));
            $this->assertSame($registry[$schedule['name']]['interval'], $schedule['interval']);
        }
        $this->assertContains('docs.reconcile', $names);
    }

    public function testItWritesNothingWithoutARegistry()
    {
        $this->assertSame([], (new SchedulesExport(sys_get_temp_dir() . '/gaia-dev-no-registry'))->build());
    }

    public function testTheCommittedFileIsCurrent()
    {
        $committed = str_replace("\r\n", "\n", file_get_contents(self::ROOT . '/docs/generated/schedules.json'));

        $this->assertSame((new SchedulesExport(self::ROOT))->build()['schedules.json'], $committed);
    }
}
