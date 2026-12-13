<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Clock;

use Gaia\Libraries\Clock\ClockState;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ClockState against the test database (Schedules D-002): repeated
 * ticks keep one row per subscriber with the latest sequence, a LISTEN
 * p4m_clock session is notified once per slot, and a tick for a slot already
 * recorded or an older one changes nothing.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ClockStateTest extends TestCase
{
    /**
     * A subscriber name only these tests use.
     */
    private const SUBSCRIBER = 'clockstate-test';

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
    }

    /**
     * @return void
     */
    public function testRepeatedTicksKeepOneRowWithTheLatestTick()
    {
        $state = new ClockState($this->db);

        $first = $state->record('clockstate-test-id-1', self::SUBSCRIBER, 7, '2026-12-14 18:00:00', 1);
        $second = $state->record('clockstate-test-id-2', self::SUBSCRIBER, 8, '2026-12-14 18:00:01', 5);

        $this->assertSame('clockstate-test-id-1', $first);
        $this->assertSame($first, $second);
        $rows = $this->db->fetchAll(
            'SELECT id, "sequence", "at", "intervalSeconds", "lastTickAt" FROM clock_state WHERE subscriber = ?',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [self::SUBSCRIBER]
        );
        $this->assertCount(1, $rows);
        $this->assertSame(8, (int) $rows[0]['sequence']);
        $this->assertSame('2026-12-14 18:00:01', substr($rows[0]['at'], 0, 19));
        $this->assertSame(5, (int) $rows[0]['intervalSeconds']);
        $this->assertNotEmpty($rows[0]['lastTickAt']);
    }

    /**
     * @return void
     */
    public function testEachTickNotifiesTheListeners()
    {
        $listener = $this->listener();
        $listener->exec('LISTEN ' . ClockState::CHANNEL);
        $state = new ClockState($this->db);

        $state->record('clockstate-test-id-1', self::SUBSCRIBER, 1, '2026-12-14 18:00:00', 1);
        $state->record('clockstate-test-id-1', self::SUBSCRIBER, 2, '2026-12-14 18:00:01', 1);

        $notices = [];
        while (($notice = $listener->getNotify(\PDO::FETCH_ASSOC, 500)) !== false) {
            $notices[] = $notice;
        }
        $mine = array_values(array_filter($notices, function ($notice) {
            return $notice['message'] === ClockState::CHANNEL && ($notice['payload'] ?? null) === self::SUBSCRIBER;
        }));
        $this->assertCount(2, $mine);
    }

    /**
     * @return void
     */
    public function testTwoSendersTickingTheSameSlotsChangeTheRowAndNotifyOncePerSlot()
    {
        $listener = $this->listener();
        $listener->exec('LISTEN ' . ClockState::CHANNEL);
        $state = new ClockState($this->db);

        foreach (['2026-12-14 18:00:00', '2026-12-14 18:00:01'] as $i => $slot) {
            $this->assertSame('clockstate-test-id-1', $state->record('clockstate-test-id-1', self::SUBSCRIBER, 100 + $i, $slot, 1));
            $this->assertSame('clockstate-test-id-1', $state->record('clockstate-test-id-2', self::SUBSCRIBER, 5000 + $i, $slot, 1));
        }

        $this->assertCount(2, $this->notices($listener));
        $stored = $this->stored();
        $this->assertSame('clockstate-test-id-1', $stored['id']);
        $this->assertSame(101, (int) $stored['sequence']);
    }

    /**
     * @return void
     */
    public function testALateTickForAnOlderSlotChangesNothing()
    {
        $listener = $this->listener();
        $listener->exec('LISTEN ' . ClockState::CHANNEL);
        $state = new ClockState($this->db);

        $state->record('clockstate-test-id-1', self::SUBSCRIBER, 11, '2026-12-14 18:00:01', 1);
        $before = $this->stored();
        $returned = $state->record('clockstate-test-id-2', self::SUBSCRIBER, 10, '2026-12-14 18:00:00', 1);

        $this->assertSame('clockstate-test-id-1', $returned);
        $this->assertEquals($before, $this->stored());
        $this->assertSame('2026-12-14 18:00:01', substr($this->stored()['at'], 0, 19));
        $this->assertCount(1, $this->notices($listener));
    }

    /**
     * @return void
     */
    public function testALowerSequenceInALaterSlotIsRecorded()
    {
        $state = new ClockState($this->db);

        $state->record('clockstate-test-id-1', self::SUBSCRIBER, 501, '2026-12-14 18:00:01', 1);
        $state->record('clockstate-test-id-1', self::SUBSCRIBER, 0, '2026-12-14 18:00:02', 1);

        $this->assertSame(0, (int) $this->stored()['sequence']);
    }

    /**
     * @return array
     */
    private function stored()
    {
        return $this->db->fetchOne(
            'SELECT id, "sequence", "at", "lastTickAt" FROM clock_state WHERE subscriber = ?',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [self::SUBSCRIBER]
        );
    }

    /**
     * The p4m_clock notifications of this test's subscriber the session has received.
     *
     * @param  \Pdo\Pgsql $listener
     * @return array
     */
    private function notices($listener)
    {
        $notices = [];
        while (($notice = $listener->getNotify(\PDO::FETCH_ASSOC, 500)) !== false) {
            if ($notice['message'] === ClockState::CHANNEL && ($notice['payload'] ?? null) === self::SUBSCRIBER) {
                $notices[] = $notice;
            }
        }

        return $notices;
    }

    /**
     * A second session on the test database, as a worker holds: it sees a
     * notification only once the tick's transaction has committed.
     *
     * @return \Pdo\Pgsql
     */
    private function listener()
    {
        $config = \Phalcon\Di\Di::getDefault()->get('config')->get('database');
        $dsn = 'pgsql:host=' . $config->get('host') . ';dbname=' . $config->get('dbname')
            . ($config->get('port') ? ';port=' . $config->get('port') : '');

        return new \Pdo\Pgsql($dsn, $config->get('username'), $config->get('password'));
    }

    /**
     * @return void
     */
    private function purge()
    {
        $this->db->execute('DELETE FROM clock_state WHERE subscriber = ?', [self::SUBSCRIBER]);
    }
}
