<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\LeaseReaper;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for LeaseReaper on the test database. Each test queues on a lane of its own and looks only at its
 * own jobs (a reaper reaps every lane), then deletes them. A second connection plays a second reaper or a worker.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LeaseReaperTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $other;

    /**
     * @var string
     */
    private $lane;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->other = \Phalcon\Di\Di::getDefault()->get('db');
        $this->lane = 'tr' . substr(md5(uniqid('', true)), 0, 12);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ([$this->db, $this->other] as $db) {
            if ($db->isUnderTransaction()) {
                $db->rollback();
            }
        }
        $this->db->execute(
            'DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE lane = ?)',
            [$this->lane]
        );
        $this->db->execute('DELETE FROM jobs WHERE lane = ?', [$this->lane]);
        $this->db->close();
        $this->other->close();
    }

    /**
     * An expired lease counts a lease_expired attempt and goes back to queued, where another claimer takes it; the
     * worker that lost it can neither renew nor succeed it.
     *
     * @return void
     */
    public function testAnExpiredLeaseIsRequeuedAndTakenByAnotherClaimer()
    {
        $queue = $this->queue();
        $id = $this->enqueue($queue);
        $queue->claim($this->lane, 'w1');
        $this->expireLease($id);

        $this->assertSame([['id' => $id, 'lane' => $this->lane, 'kind' => 'test.job', 'status' => 'queued']], $this->own($this->reaper()->reap()));

        $job = $this->job($id);
        $this->assertSame('queued', $job['status']);
        $this->assertNull($job['leaseOwner']);
        $this->assertNull($job['leaseExpiresAt']);
        $this->assertSame(1, (int) $job['attempts']);
        $this->assertStringContainsString("worker 'w1' expired", $job['lastError']);
        $attempts = $this->attempts($id);
        $this->assertCount(1, $attempts);
        $this->assertSame('lease_expired', $attempts[0]['outcome']);
        $this->assertSame('retryable', $attempts[0]['errorClass']);
        $this->assertSame(1, (int) $attempts[0]['attempt']);

        $this->assertFalse($queue->renewLease($id, 'w1'));
        $this->assertSame([$id], array_column($queue->claim($this->lane, 'w2'), 'id'));
        $this->db->begin();
        $this->assertFalse($queue->succeed($id, 'w1', new \DateTimeImmutable('-1 minute')));
        $this->db->rollback();
        $this->assertSame(2, (int) $this->job($id)['attempts']);
    }

    /**
     * A lease that is still valid is left alone.
     *
     * @return void
     */
    public function testAValidLeaseIsUntouched()
    {
        $queue = $this->queue();
        $id = $this->enqueue($queue);
        $queue->claim($this->lane, 'w1');
        $before = $this->job($id);

        $this->assertSame([], $this->own($this->reaper()->reap()));

        $this->assertSame($before, $this->job($id));
        $this->assertSame([], $this->attempts($id));
    }

    /**
     * A job whose expired attempt was its last is dead, keeps its lease owner and gets finishedAt.
     *
     * @return void
     */
    public function testAnExpiredLastAttemptIsDead()
    {
        $queue = $this->queue();
        $id = $this->enqueue($queue, ['maxAttempts' => 1]);
        $queue->claim($this->lane, 'w1');
        $this->expireLease($id);

        $this->assertSame([['id' => $id, 'lane' => $this->lane, 'kind' => 'test.job', 'status' => 'dead']], $this->own($this->reaper()->reap()));

        $job = $this->job($id);
        $this->assertSame('dead', $job['status']);
        $this->assertSame('w1', $job['leaseOwner']);
        $this->assertNotNull($job['finishedAt']);
        $this->assertSame(['lease_expired'], array_column($this->attempts($id), 'outcome'));
    }

    /**
     * A reaped job due again at once wakes its lane on p4m_jobs, once per lane; a job reaped dead wakes nothing.
     *
     * @return void
     */
    public function testAReapedJobDueAtOnceWakesItsLane()
    {
        $notifications = new JobNotifications($this->other);
        $notifications->listen([PostgresJobQueue::CHANNEL]);
        $queue = $this->queue();
        $ids = [$this->enqueue($queue), $this->enqueue($queue)];
        $queue->claim($this->lane, 'w1');
        array_map([$this, 'expireLease'], $ids);
        $this->lanesWoken($notifications, 100);

        $this->assertCount(2, $this->own($this->reaper()->reap()));
        $this->assertSame([$this->lane], $this->lanesWoken($notifications, 1000));

        $dead = $this->enqueue($queue, ['maxAttempts' => 1]);
        $queue->claim($this->lane, 'w1');
        $this->expireLease($dead);
        $this->lanesWoken($notifications, 100);
        $reaped = $this->own($this->reaper()->reap());
        $this->assertSame([['id' => $dead, 'lane' => $this->lane, 'kind' => 'test.job', 'status' => 'dead']], $reaped);
        $this->assertSame([], $this->lanesWoken($notifications, 200));
    }

    /**
     * Two reapers never count one expiry twice: while another holds the reaper lock a reaper reaps nothing, and once
     * a job is reaped a second reaper finds nothing left.
     *
     * @return void
     */
    public function testConcurrentReapersDoNotDoubleCount()
    {
        $queue = $this->queue();
        $id = $this->enqueue($queue);
        $queue->claim($this->lane, 'w1');
        $this->expireLease($id);

        $this->other->begin();
        $this->other->fetchOne(
            'SELECT pg_try_advisory_xact_lock(hashtext(?))',
            Enum::FETCH_ASSOC,
            [LeaseReaper::LOCK_NAME]
        );
        $this->assertSame([], $this->reaper()->reap(), 'the lock is held by the other reaper');
        $this->assertSame('leased', $this->job($id)['status']);
        $this->other->rollback();

        $this->assertCount(1, $this->own($this->reaper($this->other)->reap()));
        $this->assertSame([], $this->own($this->reaper()->reap()));
        $this->assertCount(1, $this->attempts($id));
        $this->assertSame(1, (int) $this->job($id)['attempts']);
    }

    /**
     * A job whose row a worker holds right now (finishing it) is skipped, not reaped under it.
     *
     * @return void
     */
    public function testAJobAWorkerIsFinishingIsSkipped()
    {
        $queue = $this->queue();
        $id = $this->enqueue($queue);
        $queue->claim($this->lane, 'w1');
        $this->expireLease($id);

        $this->other->begin();
        $this->other->fetchOne('SELECT id FROM jobs WHERE id = ? FOR UPDATE', Enum::FETCH_ASSOC, [$id]);
        $this->assertSame([], $this->own($this->reaper()->reap()));
        $this->other->rollback();

        $this->assertCount(1, $this->own($this->reaper()->reap()));
    }

    /**
     * One pass reaps past a batch, batch by batch.
     *
     * @return void
     */
    public function testAPassReapsInBatches()
    {
        $queue = $this->queue();
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->enqueue($queue);
        }
        $queue->claim($this->lane, 'w1', 5);
        foreach ($ids as $id) {
            $this->expireLease($id);
        }

        $reaped = $this->own($this->reaper(null, 2)->reap());

        $this->assertEqualsCanonicalizing($ids, array_column($reaped, 'id'));
        $this->assertSame(5, (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM jobs WHERE lane = ? AND status = \'queued\'',
            [$this->lane]
        ));
    }

    /**
     * The reaper commits its own transactions.
     *
     * @return void
     */
    public function testReapRefusesAnOpenTransaction()
    {
        $this->db->begin();
        $this->expectException(\LogicException::class);

        $this->reaper()->reap();
    }

    /**
     * @return RuntimeConfig
     */
    private function config(): RuntimeConfig
    {
        return new RuntimeConfig(['lanes' => [$this->lane, 'interactive'], 'reservedLanes' => ['interactive']]);
    }

    /**
     * @return PostgresJobQueue
     */
    private function queue(): PostgresJobQueue
    {
        return new PostgresJobQueue($this->db, $this->config());
    }

    /**
     * A reaper whose retries are due at once.
     *
     * @param \Phalcon\Db\Adapter\AdapterInterface|null $db The test's first connection by default
     * @param int $batchSize
     * @return LeaseReaper
     */
    private function reaper($db = null, int $batchSize = LeaseReaper::BATCH_SIZE): LeaseReaper
    {
        $config = $this->config();

        return new LeaseReaper($db ?? $this->db, $config, new JobFailurePolicy($config, function () {
            return 0;
        }), $batchSize);
    }

    /**
     * @param JobNotifications $notifications
     * @param int $timeoutMs
     * @return string[] The p4m_jobs payloads naming this test's lane, one per notification
     */
    private function lanesWoken(JobNotifications $notifications, int $timeoutMs): array
    {
        $lanes = array_column($notifications->wait($timeoutMs), 'payload');

        return array_values(array_filter($lanes, function ($lane) {
            return $lane === $this->lane;
        }));
    }

    /**
     * @param array[] $reaped
     * @return array[] The reaped jobs of this test's lane
     */
    private function own(array $reaped): array
    {
        return array_values(array_filter($reaped, function ($job) {
            return $job['lane'] === $this->lane;
        }));
    }

    /**
     * @param string $id
     * @return void
     */
    private function expireLease(string $id): void
    {
        $this->db->execute(
            'UPDATE jobs SET "leaseExpiresAt" = (now() AT TIME ZONE \'UTC\') - interval \'1 second\' WHERE id = ?',
            [$id]
        );
    }

    /**
     * @param PostgresJobQueue $queue
     * @param array $options
     * @return string The job's id
     */
    private function enqueue(PostgresJobQueue $queue, array $options = []): string
    {
        $this->db->begin();
        $job = $queue->enqueue(new NewJob($this->lane, 'test.job', ['n' => 1], $options));
        $this->db->commit();

        return $job['id'];
    }

    /**
     * @param string $id
     * @return array
     */
    private function job(string $id): array
    {
        return $this->db->fetchOne('SELECT * FROM jobs WHERE id = ?', Enum::FETCH_ASSOC, [$id]);
    }

    /**
     * @param string $id
     * @return array[]
     */
    private function attempts(string $id): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM job_attempts WHERE "jobId" = ? ORDER BY attempt, "startedAt"',
            Enum::FETCH_ASSOC,
            [$id]
        );
    }
}
