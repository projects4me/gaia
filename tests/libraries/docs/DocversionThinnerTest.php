<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Docs;

use Gaia\Libraries\Docs\DocversionThinner;
use PHPUnit\Framework\TestCase;

/**
 * Tests the retention selection of a doc's versions (Docs D-010).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocversionThinnerTest extends TestCase
{
    private const NOW = '2026-12-03 10:30:00';

    /**
     * @param  string $id
     * @param  string $kind
     * @param  string $modify offset from now, e.g. '-30 hours'
     * @return array
     */
    private function version(string $id, string $kind, string $modify): array
    {
        $created = (new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')))->modify($modify);

        return ['id' => $id, 'kind' => $kind, 'dateCreated' => $created->format('Y-m-d H:i:s')];
    }

    /**
     * @param  array $versions
     * @return string[] sorted ids to remove
     */
    private function select(array $versions): array
    {
        $removed = (new DocversionThinner())->select($versions, new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')));
        sort($removed);

        return $removed;
    }

    public function testNothingIsRemovedFromAnEmptyDoc(): void
    {
        $this->assertSame([], $this->select([]));
    }

    public function testEverythingUnder24HoursIsKept(): void
    {
        $this->assertSame([], $this->select([
            $this->version('a', 'auto', '-1 minute'),
            $this->version('b', 'auto', '-2 minutes'),
            $this->version('c', 'checkpoint', '-23 hours'),
            $this->version('d', 'auto', '-23 hours -1 minute'),
        ]));
    }

    public function testNamedAndRestoreAreAlwaysKept(): void
    {
        $this->assertSame([], $this->select([
            $this->version('a', 'named', '-100 days'),
            $this->version('b', 'named', '-100 days -1 minute'),
            $this->version('c', 'restore', '-100 days -2 minutes'),
            $this->version('d', 'restore', '-30 hours'),
            $this->version('e', 'restore', '-30 hours -1 minute'),
        ]));
    }

    public function testOnePerClockHourBetween24HoursAnd7Days(): void
    {
        // now 10:30; -2 days is 10:30 two days ago; both in hour 10, a third in hour 09.
        $this->assertSame(['early'], $this->select([
            $this->version('early', 'auto', '-2 days -20 minutes'),
            $this->version('late', 'auto', '-2 days'),
            $this->version('other-hour', 'auto', '-2 days -1 hour'),
        ]));
    }

    public function testOnePerDayBetween7And90Days(): void
    {
        $this->assertSame(['d1', 'd2'], $this->select([
            $this->version('d1', 'auto', '-10 days -3 hours'),
            $this->version('d2', 'checkpoint', '-10 days -2 hours'),
            $this->version('d3', 'auto', '-10 days'),
            $this->version('next-day', 'auto', '-11 days'),
        ]));
    }

    public function testOnePerIsoWeekOver90Days(): void
    {
        // 2026-12-03 minus 100 days = 2026-08-25 (Tuesday, ISO week 35).
        $this->assertSame(['w1'], $this->select([
            $this->version('w1', 'auto', '-100 days'),
            $this->version('w2', 'auto', '-99 days'),
            $this->version('other-week', 'auto', '-107 days'),
        ]));
    }

    public function testTheLatestWinsAcrossAutoAndCheckpoint(): void
    {
        $this->assertSame(['auto-older'], $this->select([
            $this->version('auto-older', 'auto', '-2 days -10 minutes'),
            $this->version('cp-newer', 'checkpoint', '-2 days'),
        ]));
    }

    public function testNamedDoesNotTakeABucketSlot(): void
    {
        $this->assertSame([], $this->select([
            $this->version('named', 'named', '-2 days'),
            $this->version('auto', 'auto', '-2 days -1 minute'),
        ]));
    }

    public function testBoundaryAt24HoursIsThinnedAndAt7DaysIsDaily(): void
    {
        // Exactly 24 hours old counts as old; a single one in its bucket stays.
        $this->assertSame([], $this->select([$this->version('a', 'auto', '-24 hours')]));
        // Exactly 7 days old is in the daily tier: same day as the other one.
        $this->assertSame(['a'], $this->select([
            $this->version('a', 'auto', '-7 days -1 hour'),
            $this->version('b', 'auto', '-7 days'),
        ]));
    }

    public function testRepeatedRunsFindNothingMore(): void
    {
        $versions = [
            $this->version('a', 'auto', '-2 days -20 minutes'),
            $this->version('b', 'auto', '-2 days'),
            $this->version('c', 'auto', '-10 days'),
            $this->version('d', 'auto', '-10 days -1 hour'),
        ];
        $removed = $this->select($versions);
        $left = array_values(array_filter($versions, function ($v) use ($removed) {
            return !in_array($v['id'], $removed, true);
        }));

        $this->assertSame([], $this->select($left));
    }

    public function testVersionARestorePointsAtIsKept(): void
    {
        $old = '2026-01-01 10:00:00';
        $now = new \DateTimeImmutable('2026-06-01 00:00:00', new \DateTimeZone('UTC'));
        $versions = [
            ['id' => 'a', 'kind' => 'auto', 'dateCreated' => $old, 'restoredFromId' => null],
            ['id' => 'b', 'kind' => 'auto', 'dateCreated' => $old, 'restoredFromId' => null],
            ['id' => 'r', 'kind' => 'restore', 'dateCreated' => '2026-05-31 10:00:00', 'restoredFromId' => 'a'],
        ];

        $this->assertSame([], (new DocversionThinner())->select($versions, $now));
    }
}
