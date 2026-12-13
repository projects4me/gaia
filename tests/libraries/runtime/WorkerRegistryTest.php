<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\WorkerRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for WorkerRegistry on the test database: the worker's row, its throttled heartbeat and its stop.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerRegistryTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var float
     */
    private $now = 1000.0;

    /**
     * @var string[]
     */
    private $ids = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ($this->ids as $id) {
            $this->db->execute('DELETE FROM workers WHERE id = ?', [$id]);
        }
    }

    /**
     * Registering inserts the running worker's row, one per registry.
     *
     * @return void
     */
    public function testRegisterInsertsTheRow()
    {
        $one = $this->registry(30);
        $two = $this->registry(30);
        $one->register('host-a', 11, ['internal', 'agent']);
        $two->register('host-b', 12, ['bulk']);

        $row = $this->row($one);
        $this->assertSame('host-a', $row['host']);
        $this->assertSame(11, (int) $row['pid']);
        $this->assertSame('internal,agent', $row['lanes']);
        $this->assertNull($row['stoppedAt']);
        $this->assertNotNull($row['startedAt']);
        $this->assertNotNull($row['lastSeenAt']);
        $this->assertNotSame($one->id(), $two->id());
        $this->assertSame('host-b', $this->row($two)['host']);
    }

    /**
     * Beats within the interval write nothing; one after it advances lastSeenAt.
     *
     * @return void
     */
    public function testHeartbeatIsThrottled()
    {
        $registry = $this->registry(30);
        $registry->register('h', 1, ['internal']);
        $this->db->execute('UPDATE workers SET "lastSeenAt" = ? WHERE id = ?', ['2000-01-01 00:00:00', $registry->id()]);

        $this->now += 29;
        $this->assertFalse($registry->beat());
        $this->assertSame('2000-01-01 00:00:00', substr((string) $this->row($registry)['lastSeenAt'], 0, 19));

        $this->now += 1;
        $this->assertTrue($registry->beat());
        $this->assertGreaterThan('2000-01-01 00:00:00', (string) $this->row($registry)['lastSeenAt']);

        $this->assertFalse($registry->beat());
    }

    /**
     * A graceful stop sets stoppedAt.
     *
     * @return void
     */
    public function testStopSetsStoppedAt()
    {
        $registry = $this->registry(30);
        $registry->register('h', 1, ['internal']);

        $registry->stop();

        $this->assertNotNull($this->row($registry)['stoppedAt']);
    }

    /**
     * A registration that failed is retried by the next heartbeat; until it succeeds, stop writes nothing.
     *
     * @return void
     */
    public function testAFailedRegistrationIsRetriedByTheHeartbeat()
    {
        $calls = [];
        $db = $this->createMock(\Phalcon\Db\Adapter\AdapterInterface::class);
        $db->method('execute')->willReturnCallback(function (string $sql) use (&$calls) {
            $calls[] = substr($sql, 0, 6);
            if (count($calls) === 1) {
                throw new \RuntimeException('down');
            }

            return true;
        });
        $registry = new WorkerRegistry($db, 30, function () {
            return $this->now;
        });

        try {
            $registry->register('h', 1, ['internal']);
            $this->fail('the first insert should fail');
        } catch (\RuntimeException $e) {
        }
        $registry->stop();
        $this->assertSame(['INSERT'], $calls);

        $this->now += 30;
        $this->assertTrue($registry->beat());
        $this->assertSame(['INSERT', 'INSERT'], $calls);

        $this->now += 30;
        $registry->beat();
        $registry->stop();
        $this->assertSame(['INSERT', 'INSERT', 'UPDATE', 'UPDATE'], $calls);
    }

    /**
     * @param int $interval
     * @return WorkerRegistry
     */
    private function registry(int $interval): WorkerRegistry
    {
        $registry = new WorkerRegistry($this->db, $interval, function () {
            return $this->now;
        });
        $this->ids[] = $registry->id();

        return $registry;
    }

    /**
     * @param WorkerRegistry $registry
     * @return array
     */
    private function row(WorkerRegistry $registry): array
    {
        return $this->db->fetchOne('SELECT * FROM workers WHERE id = ?', \Phalcon\Db\Enum::FETCH_ASSOC, [$registry->id()]);
    }
}
