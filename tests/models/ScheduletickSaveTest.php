<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models;

use Gaia\Exception\Conflict;
use Gaia\MVC\Models\Scheduletick;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration test: a schedule tick and its schedule.handler job are recorded
 * in one transaction (Schedules D-001, PP-001). A job that cannot be queued
 * leaves no tick, a tick that cannot be inserted leaves no job, and the normal
 * path queues exactly one job.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduletickSaveTest extends TestCase
{
    /**
     * A schedule of app/metadata/schedules.php and a slot on its hourly interval no other test uses.
     */
    private const NAME = 'docs.reconcile';
    private const SLOT = '2037-06-01 10:00:00';

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var mixed The global settings before a test replaced them.
     */
    private $settings;

    protected function setUp(): void
    {
        global $settings;
        $this->settings = $settings;
        if (!(new \Gaia\Libraries\Schedules\ScheduleRegistry())->has(self::NAME)) {
            // The Hermes registry is empty until ah-5677 retires the Scheduletick resource (Clock D-001).
            $this->markTestSkipped(self::NAME . ' is not in the Hermes schedule registry');
        }
        $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        global $settings;
        $settings = $this->settings;
        if ($this->db === null) {
            return;
        }
        while ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
        $this->cleanUp();
    }

    /**
     * @return void
     */
    public function testATickQueuesExactlyOneHandlerJob()
    {
        $this->assertTrue($this->tick()->save());

        $this->assertSame(1, $this->ticks());
        $this->assertSame(1, $this->jobs());
        $this->assertFalse($this->db->isUnderTransaction());
    }

    /**
     * The worker saves the tick again to set its status; that update queues no second job.
     *
     * @return void
     */
    public function testUpdatingATickQueuesNoSecondJob()
    {
        $tick = $this->tick();
        $this->assertTrue($tick->save());

        $tick->status = 'done';
        $this->assertTrue($tick->save());

        $this->assertSame(1, $this->ticks());
        $this->assertSame(1, $this->jobs());
    }

    /**
     * @return void
     */
    public function testAJobThatCannotBeQueuedLeavesNoTickAndIsReported()
    {
        $this->closeTheBulkLane();

        try {
            $this->tick()->save();
            $this->fail('The failed job insert must be reported');
        } catch (\InvalidArgumentException $e) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, $this->ticks());
        $this->assertSame(0, $this->jobs());
        $this->assertFalse($this->db->isUnderTransaction());
    }

    /**
     * @return void
     */
    public function testATickThatCannotBeInsertedLeavesNoJob()
    {
        // The slot is already recorded, without a job, so the unique (name, slot) index refuses the insert.
        $this->db->execute(
            'INSERT INTO scheduleticks (id, name, slot, status, "dateCreated", deleted) VALUES (?, ?, ?, ?, NOW(), false)',
            [create_guid(), self::NAME, self::SLOT, 'received']
        );

        try {
            $this->tick()->save();
            $this->fail('A repeated slot must be refused');
        } catch (Conflict $e) {
            $this->assertStringContainsString(self::NAME, $e->getMessage());
        }

        $this->assertSame(1, $this->ticks());
        $this->assertSame(0, $this->jobs());
        $this->assertFalse($this->db->isUnderTransaction());
    }

    /**
     * @return void
     */
    public function testASaveInsideACallersTransactionRollsBackWithIt()
    {
        $this->db->begin();
        $this->assertTrue($this->tick()->save());
        $this->db->rollback();

        $this->assertSame(0, $this->ticks());
        $this->assertSame(0, $this->jobs());
    }

    /**
     * @return Scheduletick
     */
    private function tick(): Scheduletick
    {
        $tick = new Scheduletick();
        $tick->id = create_guid();
        $tick->name = self::NAME;
        $tick->slot = '2037-06-01T10:00:00Z';

        return $tick;
    }

    /**
     * Configure the runtime with no bulk lane, so queueing the tick's job throws.
     *
     * @return void
     */
    private function closeTheBulkLane(): void
    {
        global $settings;
        $copy = $this->settings instanceof \Phalcon\Config\Config ? clone $this->settings : new \Phalcon\Config\Config([]);
        $copy->offsetSet('runtime', ['lanes' => ['interactive']]);
        $settings = $copy;
    }

    /**
     * @return int
     */
    private function ticks(): int
    {
        return (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM scheduleticks WHERE name = ? AND slot = ?',
            [self::NAME, self::SLOT]
        );
    }

    /**
     * @return int
     */
    private function jobs(): int
    {
        return (int) $this->db->fetchColumn('SELECT COUNT(*) FROM jobs WHERE "idempotencyKey" = ?', [$this->key()]);
    }

    /**
     * @return string
     */
    private function key(): string
    {
        return self::NAME . ':' . self::SLOT;
    }

    /**
     * @return void
     */
    private function cleanUp(): void
    {
        $this->db->execute(
            'DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE "idempotencyKey" = ?)',
            [$this->key()]
        );
        $this->db->execute('DELETE FROM jobs WHERE "idempotencyKey" = ?', [$this->key()]);
        $this->db->execute('DELETE FROM scheduleticks WHERE name = ? AND slot = ?', [self::NAME, self::SLOT]);
    }
}
