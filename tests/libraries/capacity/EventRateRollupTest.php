<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Capacity;

use Gaia\Libraries\Capacity\EventRateRollup;
use Gaia\Libraries\Retention\RetentionCleanup;
use Gaia\Libraries\Retention\RetentionSettings;
use Gaia\Libraries\Retention\RetentionTargets;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the hourly event rate rollup (Runtime D-017) on the test database. Rows are dated in the year
 * 2000 and the rollup runs "now" in June 2000, so no other test's rows are counted or cleaned up with them.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class EventRateRollupTest extends TestCase
{
    private const NOW = '2000-06-01 12:30:00';

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string[]
     */
    private $outboxIds = [];

    /**
     * @var string[]
     */
    private $inboxIds = [];

    /**
     * @var string
     */
    private $workspaceId;

    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->workspaceId = create_guid();
    }

    protected function tearDown(): void
    {
        foreach ($this->outboxIds as $id) {
            $this->db->execute('DELETE FROM outbox WHERE id = ?', [$id]);
        }
        foreach ($this->inboxIds as $id) {
            $this->db->execute('DELETE FROM integration_inbox WHERE id = ?', [$id]);
        }
        $this->db->execute('DELETE FROM event_rates WHERE "hourStart" < ?', ['2001-01-01 00:00:00']);
    }

    public function testRowsInTwoHoursGiveTwoCountsPerNameAndWorkspace()
    {
        $connection = create_guid();
        $this->outbox('issue.created', '2000-06-01 09:05:00');
        $this->outbox('issue.created', '2000-06-01 09:55:00');
        $this->outbox('issue.created', '2000-06-01 10:10:00');
        $this->outbox('issue.updated', '2000-06-01 10:20:00');
        $this->inbox($connection, 'push', '2000-06-01 09:30:00');
        $this->inbox($connection, 'push', '2000-06-01 10:30:00');
        $this->inbox($connection, 'push', '2000-06-01 10:40:00');

        (new EventRateRollup($this->db))->run(new \DateTimeImmutable(self::NOW));

        $this->assertSame([
            'event|issue.created|2000-06-01 09:00:00|2',
            'event|issue.created|2000-06-01 10:00:00|1',
            'event|issue.updated|2000-06-01 10:00:00|1',
            'webhook|push|2000-06-01 09:00:00|1',
            'webhook|push|2000-06-01 10:00:00|2',
        ], $this->rates());
    }

    public function testTheCurrentHourIsNotRolledUpYet()
    {
        $this->outbox('issue.created', '2000-06-01 12:10:00');

        (new EventRateRollup($this->db))->run(new \DateTimeImmutable(self::NOW));

        $this->assertSame([], $this->rates());
    }

    public function testRunningTwiceGivesTheSameCountsAndRollsUpLaterHoursOnTheNextRun()
    {
        $connection = create_guid();
        $this->outbox('issue.created', '2000-06-01 09:05:00');
        $this->inbox($connection, 'push', '2000-06-01 09:30:00');
        $rollup = new EventRateRollup($this->db);

        $rollup->run(new \DateTimeImmutable(self::NOW));
        $first = $this->rates();
        $rollup->run(new \DateTimeImmutable(self::NOW));
        $this->assertSame($first, $this->rates());

        $this->outbox('issue.created', '2000-06-01 12:10:00');
        $rollup->run(new \DateTimeImmutable('2000-06-01 13:00:01'));
        $this->assertSame([
            'event|issue.created|2000-06-01 09:00:00|1',
            'event|issue.created|2000-06-01 12:00:00|1',
            'webhook|push|2000-06-01 09:00:00|1',
        ], $this->rates());
    }

    public function testRowsOlderThanNinetyDaysAreCleanedUp()
    {
        $this->outbox('issue.created', '2000-01-01 09:05:00');
        $this->outbox('issue.created', '2000-05-31 09:05:00');
        (new EventRateRollup($this->db))->run(new \DateTimeImmutable(self::NOW));

        $settings = RetentionSettings::fromSettings();
        $cleanup = new RetentionCleanup(RetentionTargets::all($this->db, $settings), $settings);
        $cleanup->run(new \DateTimeImmutable(self::NOW));

        $this->assertSame(['event|issue.created|2000-05-31 09:00:00|1'], $this->rates());
    }

    /**
     * @return string[] The rows of this test's workspace, as source|name|hour|count.
     */
    private function rates(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT source, name, to_char("hourStart", \'YYYY-MM-DD HH24:MI:SS\') AS hour, count FROM event_rates'
            . ' WHERE "workspaceId" = ? ORDER BY source, name, "hourStart"',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [$this->workspaceId]
        );

        return array_map(function ($row) {
            return $row['source'] . '|' . $row['name'] . '|' . $row['hour'] . '|' . $row['count'];
        }, $rows);
    }

    private function outbox(string $name, string $createdAt): void
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO outbox (id, "eventId", "eventName", "workspaceId", payload, origin, "createdAt")'
            . ' VALUES (?, ?, ?, ?, \'{}\', \'{}\', ?)',
            [$id, create_guid(), $name, $this->workspaceId, $createdAt]
        );
        $this->outboxIds[] = $id;
    }

    private function inbox(string $connectionId, string $type, string $receivedAt): void
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO integration_inbox (id, "connectionId", "workspaceId", "deliveryId", "eventType", payload,'
            . ' status, "receivedAt", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, ?, ?, ?, \'{}\', \'processed\', ?, ?, ?, false)',
            [$id, $connectionId, $this->workspaceId, create_guid(), $type, $receivedAt, $receivedAt, $receivedAt]
        );
        $this->inboxIds[] = $id;
    }
}
