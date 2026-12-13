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
 * p4m_clock session is notified of each tick, and a lower sequence is
 * recorded and logged as a restart.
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
    public function testALowerSequenceIsRecordedAndLoggedAsARestart()
    {
        $logger = new class {
            public $warnings = [];

            public function warning($message)
            {
                $this->warnings[] = $message;
            }
        };
        $state = new ClockState($this->db, $logger);

        $state->record('clockstate-test-id-1', self::SUBSCRIBER, 500, '2026-12-14 18:00:00', 1);
        $state->record('clockstate-test-id-1', self::SUBSCRIBER, 501, '2026-12-14 18:00:01', 1);
        $state->record('clockstate-test-id-1', self::SUBSCRIBER, 0, '2026-12-14 18:00:02', 1);
        $state->record('clockstate-test-id-1', self::SUBSCRIBER, 1, '2026-12-14 18:00:03', 1);

        $this->assertCount(1, $logger->warnings);
        $this->assertStringContainsString('from 501 to 0', $logger->warnings[0]);
        $stored = $this->db->fetchOne(
            'SELECT "sequence" FROM clock_state WHERE subscriber = ?',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [self::SUBSCRIBER]
        );
        $this->assertSame(1, (int) $stored['sequence']);
    }

    /**
     * @return void
     */
    public function testAnOlderTickFinishingLateChangesNothing()
    {
        $logger = new class {
            public $warnings = [];

            public function warning($message)
            {
                $this->warnings[] = $message;
            }
        };
        $listener = $this->listener();
        $listener->exec('LISTEN ' . ClockState::CHANNEL);
        $state = new ClockState($this->db, $logger);

        $first = $state->record('clockstate-test-id-1', self::SUBSCRIBER, 11, '2026-12-14 18:00:01', 1);
        $stale = $state->record('clockstate-test-id-2', self::SUBSCRIBER, 10, '2026-12-14 18:00:00', 1);
        $state->record('clockstate-test-id-1', self::SUBSCRIBER, 12, '2026-12-14 18:00:02', 1);

        $this->assertSame($first, $stale);
        $this->assertCount(0, $logger->warnings);
        $stored = $this->db->fetchOne(
            'SELECT "sequence" FROM clock_state WHERE subscriber = ?',
            \Phalcon\Db\Enum::FETCH_ASSOC,
            [self::SUBSCRIBER]
        );
        $this->assertSame(12, (int) $stored['sequence']);
        $notices = [];
        while (($notice = $listener->getNotify(\PDO::FETCH_ASSOC, 500)) !== false) {
            $notices[] = $notice;
        }
        $mine = array_filter($notices, function ($notice) {
            return $notice['message'] === ClockState::CHANNEL && ($notice['payload'] ?? null) === self::SUBSCRIBER;
        });
        $this->assertCount(2, $mine);
    }

    /**
     * @return void
     */
    public function testIsResetComparesWithTheStoredSequence()
    {
        $this->assertFalse(ClockState::isReset(null, 0));
        $this->assertFalse(ClockState::isReset('4', 5));
        $this->assertFalse(ClockState::isReset(5, 5));
        $this->assertTrue(ClockState::isReset('5', 4));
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
