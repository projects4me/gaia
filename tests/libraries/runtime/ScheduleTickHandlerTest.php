<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\Handlers\ScheduleTickHandler;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\Worker;
use Gaia\Libraries\Runtime\WorkerSignals;
use Gaia\Libraries\Schedules\ScheduleDispatcher;
use Gaia\Libraries\Schedules\ScheduleHandler;
use Gaia\Libraries\Schedules\ScheduleRegistry;
use Gaia\Libraries\Schedules\ScheduleTickEnqueuer;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\LeaseReaper;
use Phalcon\Db\Enum;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Integration test: a schedule.handler job under worker drain runs the registered handler and marks the tick done or
 * failed; a repeated slot queues nothing new.
 *
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ScheduleTickHandlerTest extends TestCase
{
    private const SLOT = '2037-01-01 10:00:00';

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        ScheduleTickOkHandler::$runs = 0;
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        if ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
        $this->cleanUp();
    }

    public function testDrainRunsTheHandlerAndMarksTheTickDone()
    {
        $this->insertTick();
        $this->enqueue(ScheduleTickOkHandler::class);

        $this->assertGreaterThanOrEqual(1, $this->worker(ScheduleTickOkHandler::class)->drain(['bulk']));

        $this->assertSame(1, ScheduleTickOkHandler::$runs);
        $this->assertSame('done', $this->tickStatus());
    }

    public function testAThrowingHandlerMarksTheTickFailedAndTheJobSucceeds()
    {
        $this->insertTick();
        $this->enqueue(ScheduleTickBadHandler::class);

        $this->worker(ScheduleTickBadHandler::class)->drain(['bulk']);

        $this->assertSame('failed', $this->tickStatus());
        $this->assertSame('succeeded', $this->jobStatus());
    }

    public function testAJobWithoutATickIsNotRetried()
    {
        $this->enqueue(ScheduleTickOkHandler::class);

        $this->worker(ScheduleTickOkHandler::class)->drain(['bulk']);

        $this->assertSame(0, ScheduleTickOkHandler::$runs);
        $this->assertSame('dead', $this->jobStatus());
    }

    public function testARepeatedSlotQueuesNoSecondJob()
    {
        $first = $this->enqueue(ScheduleTickOkHandler::class);
        $second = $this->enqueue(ScheduleTickOkHandler::class);

        $this->assertSame($first, $second);
        $this->assertSame(1, (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM jobs WHERE "idempotencyKey" = ?',
            [ScheduleTickOkHandler::NAME . ':' . self::SLOT]
        ));
    }

    private function enqueue(string $handler): string
    {
        $queue = new PostgresJobQueue($this->db, new RuntimeConfig());
        $this->db->begin();
        $row = (new ScheduleTickEnqueuer($queue))->enqueue(
            ScheduleTickOkHandler::NAME,
            new \DateTimeImmutable(self::SLOT, new \DateTimeZone('UTC'))
        );
        $this->db->commit();

        return $row['id'];
    }

    private function worker(string $handlerClass): Worker
    {
        $config = new RuntimeConfig();
        $registry = new ScheduleRegistry([ScheduleTickOkHandler::NAME => ['interval' => 60, 'handler' => $handlerClass]]);
        $logger = new class {
            public function error($line)
            {
            }
        };
        $handlers = new JobHandlers([new ScheduleTickHandler(new ScheduleDispatcher($registry, 5, $logger))]);

        return new Worker(
            new PostgresJobQueue($this->db, $config),
            new PostgresJobQueue($this->db, $config),
            $this->db,
            new JobNotifications($this->db),
            $handlers,
            $config,
            new WorkerSignals(25),
            new LeaseReaper($this->db, $config, new JobFailurePolicy($config, function () {
                return 0;
            })),
            new Logger('test', ['main' => new \Phalcon\Logger\Adapter\Noop()]),
            'test-worker'
        );
    }

    private function insertTick(): void
    {
        $this->db->execute(
            'INSERT INTO scheduleticks (id, name, slot, status, "dateCreated", deleted) VALUES (?, ?, ?, ?, NOW(), false)',
            [md5(uniqid('', true)), ScheduleTickOkHandler::NAME, self::SLOT, 'received']
        );
    }

    private function jobStatus(): string
    {
        return (string) $this->db->fetchColumn(
            'SELECT status FROM jobs WHERE "idempotencyKey" = ?',
            [ScheduleTickOkHandler::NAME . ':' . self::SLOT]
        );
    }

    private function tickStatus(): string
    {
        return (string) $this->db->fetchColumn(
            'SELECT status FROM scheduleticks WHERE name = ? AND slot = ?',
            [ScheduleTickOkHandler::NAME, self::SLOT]
        );
    }

    private function cleanUp(): void
    {
        $this->db->execute(
            'DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE "idempotencyKey" = ?)',
            [ScheduleTickOkHandler::NAME . ':' . self::SLOT]
        );
        $this->db->execute('DELETE FROM jobs WHERE "idempotencyKey" = ?', [ScheduleTickOkHandler::NAME . ':' . self::SLOT]);
        $this->db->execute('DELETE FROM scheduleticks WHERE name = ?', [ScheduleTickOkHandler::NAME]);
    }
}

class ScheduleTickOkHandler implements ScheduleHandler
{
    public const NAME = 'test.tick';
    public static $runs = 0;

    public function run(\DateTimeImmutable $slot, \DateTimeImmutable $deadline): array
    {
        self::$runs++;

        return [];
    }
}

class ScheduleTickBadHandler implements ScheduleHandler
{
    public function run(\DateTimeImmutable $slot, \DateTimeImmutable $deadline): array
    {
        throw new \LogicException('boom');
    }
}
