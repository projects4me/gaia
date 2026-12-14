<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Schedules;

use Gaia\Libraries\Schedules\ScheduleRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Tests the schedule registry (Schedules D-001).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleRegistryTest extends TestCase
{
    /**
     * @return void
     */
    public function testTheRegistryFileNoLongerListsDocsReconcile()
    {
        // docs.reconcile is a system schedule now (Clock D-001), not a Hermes tick.
        $registry = new ScheduleRegistry();

        $this->assertFalse($registry->has('docs.reconcile'));
        $this->assertNotContains('docs.reconcile', $registry->names());
    }

    /**
     * @return void
     */
    public function testAnUnknownNameIsNotRecorded()
    {
        $registry = new ScheduleRegistry(['a.b' => ['interval' => 60]]);

        $this->assertFalse($registry->has('a.c'));
        $this->assertFalse($registry->has(null));
        $this->assertFalse($registry->has(['a.b']));
        $this->expectException(\OutOfBoundsException::class);
        $registry->interval('a.c');
    }

    /**
     * @return void
     */
    public function testAnIntervalMustBeAPositiveWholeNumber()
    {
        foreach ([0, -60, '3600', 1.5, null] as $interval) {
            try {
                new ScheduleRegistry(['a.b' => ['interval' => $interval]]);
                $this->fail('Accepted interval ' . var_export($interval, true));
            } catch (\UnexpectedValueException $e) {
                $this->assertStringContainsString('a.b', $e->getMessage());
            }
        }
    }
}
