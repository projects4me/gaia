<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Integrations\Execution\IntegrationExecuteJob;
use Gaia\Libraries\Integrations\Jobs\OptionListJob;
use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Runtime\CoreLoadReader;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RateLimitedJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\QueueCeiling;
use Gaia\Libraries\Runtime\QueueCeilingReached;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for PostgresJobQueue on the test database. Each test queues on lanes of its own, so it sees only
 * its own jobs, and deletes them afterwards. A second connection plays a second worker.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class PostgresJobQueueTest extends TestCase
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
     * @var string
     */
    private $otherLane;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->other = \Phalcon\Di\Di::getDefault()->get('db');
        $suffix = substr(md5(uniqid('', true)), 0, 12);
        $this->lane = 'ta' . $suffix;
        $this->otherLane = 'tb' . $suffix;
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
            'DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE lane IN (?, ?))',
            [$this->lane, $this->otherLane]
        );
        $this->db->execute('DELETE FROM jobs WHERE lane IN (?, ?)', [$this->lane, $this->otherLane]);
        $this->db->execute('DELETE FROM runtime_keys WHERE starts_with("key", ?)', [$this->lane]);
        $this->db->close();
        $this->other->close();
    }

    /**
     * Queuing the same idempotency key twice while the first job is live queues one job; once it has finished, the
     * key can be queued again.
     *
     * @return void
     */
    public function testEnqueueIsIdempotentAmongLiveJobs()
    {
        $queue = $this->queue();
        $first = $this->enqueue($queue, ['idempotencyKey' => $this->lane . ':step:1']);
        $again = $this->enqueue($queue, ['idempotencyKey' => $this->lane . ':step:1']);

        $this->assertSame($first['id'], $again['id']);
        $this->assertSame(1, $this->jobCount('lane = ?', [$this->lane]));

        $claimed = $queue->claim($this->lane, 'w1');
        $this->assertSame($first['id'], $claimed[0]['id']);
        $this->enqueue($queue, ['idempotencyKey' => $this->lane . ':step:1']);
        $this->assertSame(1, $this->jobCount('lane = ?', [$this->lane]), 'a leased job is still live');

        $this->db->begin();
        $this->assertTrue($queue->succeed($first['id'], 'w1', new \DateTimeImmutable('-2 seconds')));
        $this->db->commit();
        $replay = $this->enqueue($queue, ['idempotencyKey' => $this->lane . ':step:1']);

        $this->assertNotSame($first['id'], $replay['id']);
        $this->assertSame('queued', $replay['status']);
    }

    /**
     * A job is queued only inside the caller's transaction, and only on an open lane.
     *
     * @return void
     */
    public function testEnqueueNeedsATransactionAndAnOpenLane()
    {
        $queue = $this->queue();
        try {
            $queue->enqueue(new NewJob($this->lane, 'test.job'));
            $this->fail('A job was queued outside a transaction.');
        } catch (\LogicException $e) {
            $this->assertSame(0, $this->jobCount('lane = ?', [$this->lane]));
        }

        $this->db->begin();
        $this->expectException(\InvalidArgumentException::class);
        $queue->enqueue(new NewJob('interactive', 'test.job'));
    }

    /**
     * A job queued in a transaction that rolls back does not exist.
     *
     * @return void
     */
    public function testRolledBackEnqueueLeavesNoJob()
    {
        $this->db->begin();
        $this->queue()->enqueue(new NewJob($this->lane, 'test.job'));
        $this->db->rollback();

        $this->assertSame(0, $this->jobCount('lane = ?', [$this->lane]));
    }

    /**
     * A job due now wakes the lane's listeners when the transaction commits; a job due later does not.
     *
     * @return void
     */
    public function testEnqueueNotifiesTheLaneWhenTheJobIsDueNow()
    {
        $listener = $this->listener();
        $listener->exec('LISTEN ' . PostgresJobQueue::CHANNEL);

        $this->enqueue($this->queue(), ['dueAt' => new \DateTimeImmutable('+1 hour')]);
        $this->assertSame([], $this->notifications($listener));

        $this->enqueue($this->queue());
        $notifications = $this->notifications($listener);
        $listener->exec('UNLISTEN *');

        $this->assertSame([$this->lane], $notifications);
    }

    /**
     * Two workers claiming at once never get the same job: while one claim is still open, the other skips the jobs
     * it holds, and after it commits they are leased.
     *
     * @return void
     */
    public function testConcurrentClaimersNeverGetTheSameJob()
    {
        $queue = $this->queue();
        for ($i = 0; $i < 6; $i++) {
            $this->enqueue($queue);
        }

        // The first worker's claim, held open between its candidate query and its commit.
        $this->other->begin();
        $held = $this->other->fetchAll(
            PostgresJobQueue::CLAIM_CANDIDATES,
            Enum::FETCH_ASSOC,
            [$this->lane, 1.0, '{}', 1, 1.0, '{}', 1, '[]', 3]
        );
        $heldIds = array_column($held, 'id');
        $this->other->execute(
            'UPDATE jobs SET status = \'leased\', "leaseOwner" = \'w1\''
            . ' WHERE id IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))',
            [json_encode($heldIds)]
        );

        $second = array_column($queue->claim($this->lane, 'w2'), 'id');
        $this->other->commit();
        $third = array_column($queue->claim($this->lane, 'w3'), 'id');

        $this->assertCount(3, $heldIds);
        $this->assertCount(3, $second);
        $this->assertSame([], array_intersect($heldIds, $second));
        $this->assertSame([], $third, 'every job is leased once');
        $this->assertSame(3, $this->jobCount('lane = ? AND "leaseOwner" = ? AND attempts = 1', [$this->lane, 'w2']));
    }

    /**
     * With a cap of 1, one job of a concurrency key is leased at a time; the next is claimable once it succeeds.
     *
     * @return void
     */
    public function testConcurrencyCapOfOne()
    {
        $queue = $this->queue();
        $key = $this->lane . ':entity:1';
        $first = $this->enqueue($queue, ['concurrencyKey' => $key, 'priority' => 1]);
        $second = $this->enqueue($queue, ['concurrencyKey' => $key, 'priority' => 2]);
        $free = $this->enqueue($queue, ['priority' => 3]);

        $claimed = array_column($queue->claim($this->lane, 'w1'), 'id');
        $this->assertSame([$first['id'], $free['id']], $claimed);
        $this->assertSame([], $queue->claim($this->lane, 'w2'), 'the key is at its cap');

        $this->db->begin();
        $queue->succeed($first['id'], 'w1', new \DateTimeImmutable());
        $this->db->commit();

        $this->assertSame([$second['id']], array_column($queue->claim($this->lane, 'w2'), 'id'));
    }

    /**
     * A backlog of one key at its cap filling the first candidates does not keep a claim from leasing the jobs
     * behind it.
     *
     * @return void
     */
    public function testBacklogOfOneKeyDoesNotHoldBackTheLane()
    {
        $queue = $this->queue();
        $key = $this->lane . ':entity:1';
        $first = $this->enqueue($queue, ['concurrencyKey' => $key, 'priority' => 1]);
        $this->enqueue($queue, ['concurrencyKey' => $key, 'priority' => 2]);
        $this->enqueue($queue, ['concurrencyKey' => $key, 'priority' => 3]);
        $free = $this->enqueue($queue, ['priority' => 4]);

        $this->assertSame([$first['id'], $free['id']], array_column($queue->claim($this->lane, 'w1', 2), 'id'));
    }

    /**
     * With the caps of config/runtime.php, the field-choice jobs of a connection (options:<id>, cap 2) are claimed
     * while an execute of that connection (connection:<id>, cap 1) is leased (Integrations D-026).
     *
     * @return void
     */
    public function testOptionJobsOfAConnectionAreClaimableWhileItsExecuteRuns()
    {
        $caps = (static function () {
            $config = [];
            require dirname(__DIR__, 3) . '/config/runtime.php';

            return $config['runtime']['concurrencyCaps'];
        })();
        $queue = $this->queue(['concurrencyCaps' => $caps]);
        $connectionId = 'c-' . $this->lane;
        $execute = $this->enqueue($queue, ['concurrencyKey' => IntegrationExecuteJob::CONCURRENCY_PREFIX . $connectionId, 'priority' => 1]);
        $this->assertSame([$execute['id']], array_column($queue->claim($this->lane, 'w1'), 'id'));

        $options = [];
        for ($i = 0; $i < 3; $i++) {
            $options[] = $this->enqueue($queue, ['concurrencyKey' => OptionListJob::CONCURRENCY_PREFIX . $connectionId, 'priority' => 2 + $i])['id'];
        }

        $this->assertSame(array_slice($options, 0, 2), array_column($queue->claim($this->lane, 'w2'), 'id'), 'two option jobs run beside the execute');
        $this->assertSame([], $queue->claim($this->lane, 'w3'), 'the options: key is at its cap of 2');
    }

    /**
     * A claimer skips a concurrency key another claimer is leasing jobs of right now, and the cap of the key's
     * longest configured prefix applies.
     *
     * @return void
     */
    public function testKeyBusyInAnotherClaimIsSkippedAndPrefixCapsApply()
    {
        $prefix = $this->lane . ':conn:';
        $queue = $this->queue(['concurrencyCaps' => [$prefix => 2]]);
        for ($i = 0; $i < 3; $i++) {
            $this->enqueue($queue, ['concurrencyKey' => $prefix . '1']);
        }

        $this->other->begin();
        $this->other->fetchOne(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            Enum::FETCH_ASSOC,
            [PostgresJobQueue::CHANNEL . '.concurrency:' . $prefix . '1']
        );
        $this->assertSame([], $queue->claim($this->lane, 'w1'));
        $this->other->rollback();

        $this->assertCount(2, $queue->claim($this->lane, 'w1'));
        $this->assertSame([], $queue->claim($this->lane, 'w2'));
    }

    /**
     * The jobs of a held key, whichever key column carries it, stay queued and are not claimed; once the key is
     * released they are, and the release wakes the open lanes. A hold that has run out holds nothing.
     *
     * @return void
     */
    public function testHeldKeyIsNotClaimedUntilReleased()
    {
        $queue = $this->queue(['concurrencyCaps' => [$this->lane . ':connection:' => 5]]);
        $key = $this->lane . ':connection:1';
        $this->db->begin();
        $queue->holdKey($key, new \DateTimeImmutable('+10 years'), 'circuit_open');
        $this->db->commit();
        $first = $this->enqueue($queue, ['concurrencyKey' => $key, 'priority' => 1]);
        $grouped = $this->enqueue($queue, ['groupKey' => $key, 'concurrencyKey' => $this->lane . ':x', 'priority' => 2]);
        $free = $this->enqueue($queue, ['priority' => 3]);

        $this->assertSame([$free['id']], array_column($queue->claim($this->lane, 'w1'), 'id'));
        $this->assertSame('queued', $this->job($first['id'])['status']);
        $this->assertSame('circuit_open', $this->db->fetchColumn(
            'SELECT reason FROM runtime_keys WHERE "key" = ?',
            [$key]
        ));

        $listener = $this->listener();
        $listener->exec('LISTEN ' . PostgresJobQueue::CHANNEL);
        $queue->releaseKey($key);
        $this->assertContains($this->lane, $this->notifications($listener));
        $this->assertSame(0, (int) $this->db->fetchColumn('SELECT COUNT(*) FROM runtime_keys WHERE "key" = ?', [$key]));

        $this->assertSame([$first['id'], $grouped['id']], array_column($queue->claim($this->lane, 'w1'), 'id'));

        $queue->holdKey($key, new \DateTimeImmutable('-1 second'), 'circuit_open');
        $this->assertSame(
            0,
            (int) $this->db->fetchColumn('SELECT COUNT(*) FROM runtime_keys WHERE "key" = ?', [$key]),
            'a hold already past leaves no row'
        );
        $queue->holdKey($key, new \DateTimeImmutable('@' . PHP_INT_MAX), 'circuit_open');
        $this->assertSame('9999-12-31 23:59:59', $this->db->fetchColumn(
            'SELECT "heldUntil" FROM runtime_keys WHERE "key" = ?',
            [$key]
        ), 'a time past what Postgres stores holds until 9999');
        $this->db->execute(
            'UPDATE runtime_keys SET "heldUntil" = (now() AT TIME ZONE \'UTC\') - interval \'1 second\' WHERE "key" = ?',
            [$key]
        );
        $late = $this->enqueue($queue, ['concurrencyKey' => $this->lane . ':connection:2', 'groupKey' => $key]);
        $this->db->begin();
        $queue->succeed($first['id'], 'w1', new \DateTimeImmutable());
        $this->db->commit();
        $this->assertSame([$late['id']], array_column($queue->claim($this->lane, 'w1'), 'id'), 'an expired hold');
    }

    /**
     * A key's own cap beats the cap of its prefix, both ways, and removing it gives the prefix cap back.
     *
     * @return void
     */
    public function testExactKeyCapBeatsThePrefixCap()
    {
        $prefix = $this->lane . ':conn:';
        $queue = $this->queue(['concurrencyCaps' => [$prefix => 1]]);
        $queue->setKeyCap($prefix . 'wide', 3);
        $queue->setKeyCap($prefix . 'narrow', 1);
        for ($i = 0; $i < 4; $i++) {
            $this->enqueue($queue, ['concurrencyKey' => $prefix . 'wide']);
            $this->enqueue($queue, ['concurrencyKey' => $prefix . 'other']);
        }

        $claimed = $queue->claim($this->lane, 'w1', 10);
        $byKey = array_count_values(array_column($claimed, 'concurrencyKey'));
        $this->assertSame(3, $byKey[$prefix . 'wide']);
        $this->assertSame(1, $byKey[$prefix . 'other']);
        $this->assertSame([], $queue->claim($this->lane, 'w2'), 'every key is at its cap');

        $queue->setKeyCap($prefix . 'other', 2);
        $this->assertSame(
            [$prefix . 'other'],
            array_column($queue->claim($this->lane, 'w2', 10), 'concurrencyKey'),
            'a raised cap leaves room'
        );

        $queue->setKeyCap($prefix . 'wide', null);
        $queue->setKeyCap($prefix . 'other', null);
        $this->assertSame(
            1,
            (int) $this->db->fetchColumn(
                'SELECT COUNT(*) FROM runtime_keys WHERE starts_with("key", ?)',
                [$prefix]
            ),
            'only the narrow key keeps a row'
        );
    }

    /**
     * Integrations D-012: the adaptive cap halves from the key's cap (else the configured prefix cap), never below 1,
     * the claim keeps to the lower of the two caps, healthy calls raise it by 1 per step until it reaches the cap and
     * is removed, and a key without one is left alone.
     *
     * @return void
     */
    public function testAdaptiveCapHalvesRisesAndBoundsTheClaim()
    {
        $prefix = $this->lane . ':conn:';
        $queue = $this->queue(['concurrencyCaps' => [$prefix => 6]]);
        $capped = $prefix . 'capped';
        $queue->setKeyCap($capped, 4);
        for ($i = 0; $i < 5; $i++) {
            $this->enqueue($queue, ['concurrencyKey' => $capped]);
        }

        $this->assertSame([2, 1, 1], [
            $queue->halveAdaptiveCap($capped),
            $queue->halveAdaptiveCap($capped),
            $queue->halveAdaptiveCap($capped),
        ]);
        $this->assertSame(3, $queue->halveAdaptiveCap($prefix . 'bare'), 'a key without a row starts from its prefix cap');
        $this->assertCount(1, $queue->claim($this->lane, 'w1', 10), 'the claim keeps to the adaptive cap');

        $this->assertSame(1, $queue->countHealthyCall($capped, 2));
        $this->assertSame(2, $queue->countHealthyCall($capped, 2));
        $this->assertCount(1, $queue->claim($this->lane, 'w2', 10), 'a raised cap leaves room');
        foreach ([2, 3, 3, null, null] as $expected) {
            $this->assertSame($expected, $queue->countHealthyCall($capped, 2));
        }
        $this->assertCount(2, $queue->claim($this->lane, 'w3', 10), 'at the cap only the cap applies');

        $this->assertNull($queue->countHealthyCall($prefix . 'none', 2), 'a key without an adaptive cap is left alone');
        $queue->setKeyCap($prefix . 'bare', null);
        $this->assertSame(
            [$capped],
            array_column(
                $this->db->fetchAll(
                    'SELECT "key" FROM runtime_keys WHERE starts_with("key", ?)',
                    Enum::FETCH_ASSOC,
                    [$prefix]
                ),
                'key'
            ),
            'a key whose adaptive cap was cleared with its cap leaves no row'
        );
    }

    /**
     * A job whose group key is at its cap waits while a job of another group is claimed; the group key counts the
     * leased jobs carrying it whatever their own concurrency key.
     *
     * @return void
     */
    public function testGroupKeyAtItsCapWaitsWhileAnotherGroupIsClaimed()
    {
        $workspace = $this->lane . ':workspace:';
        $queue = $this->queue(['concurrencyCaps' => [$workspace => 1, $this->lane . ':connection:' => 5]]);
        $first = $this->enqueue($queue, [
            'concurrencyKey' => $this->lane . ':connection:1',
            'groupKey' => $workspace . 'a',
            'priority' => 1,
        ]);
        $waiting = $this->enqueue($queue, [
            'concurrencyKey' => $this->lane . ':connection:2',
            'groupKey' => $workspace . 'a',
            'priority' => 2,
        ]);
        $otherGroup = $this->enqueue($queue, [
            'concurrencyKey' => $this->lane . ':connection:3',
            'groupKey' => $workspace . 'b',
            'priority' => 3,
        ]);

        $this->assertSame([$first['id']], array_column($queue->claim($this->lane, 'w1', 1), 'id'));
        $this->assertSame([$otherGroup['id']], array_column($queue->claim($this->lane, 'w2', 5), 'id'));
        $this->assertSame('queued', $this->job($waiting['id'])['status']);
        $this->assertSame($workspace . 'a', $this->job($waiting['id'])['groupKey']);

        $this->db->begin();
        $queue->succeed($first['id'], 'w1', new \DateTimeImmutable());
        $this->db->commit();
        $this->assertSame([$waiting['id']], array_column($queue->claim($this->lane, 'w1'), 'id'));
    }

    /**
     * A key, a cap and a hold reason are checked before anything is written, and a job's two keys must differ.
     *
     * @return void
     */
    public function testKeySettingsAreChecked()
    {
        $queue = $this->queue();
        foreach ([
            function () use ($queue) {
                $queue->setKeyCap('', 1);
            },
            function () use ($queue) {
                $queue->setKeyCap($this->lane . ':k', 0);
            },
            function () use ($queue) {
                $queue->setKeyCap($this->lane . ':k', 2147483648);
            },
            function () use ($queue) {
                $queue->holdKey($this->lane . ':k', new \DateTimeImmutable('+1 hour'), '  ');
            },
            function () use ($queue) {
                $queue->holdKey(str_repeat('k', 256), new \DateTimeImmutable(), 'r');
            },
            function () use ($queue) {
                $queue->holdKey($this->lane . ':k', new \DateTimeImmutable(), '');
            },
            function () use ($queue) {
                $queue->releaseKey('');
            },
            function () {
                new NewJob($this->lane, 'test.job', [], ['concurrencyKey' => 'same', 'groupKey' => 'same']);
            },
        ] as $i => $call) {
            try {
                $call();
                $this->fail("call {$i} was not refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame(
            0,
            (int) $this->db->fetchColumn('SELECT COUNT(*) FROM runtime_keys WHERE starts_with("key", ?)', [$this->lane])
        );
    }

    /**
     * Jobs are claimed lowest priority first, then earliest dueAt; a job due later is not claimed, nor a job of
     * another lane.
     *
     * @return void
     */
    public function testClaimOrderAndFutureJobs()
    {
        $queue = $this->queue();
        $later = $this->enqueue($queue, ['priority' => 1, 'dueAt' => new \DateTimeImmutable('-1 minute')]);
        $urgent = $this->enqueue($queue, ['priority' => 0, 'dueAt' => new \DateTimeImmutable('-1 minute')]);
        $earlier = $this->enqueue($queue, ['priority' => 1, 'dueAt' => new \DateTimeImmutable('-2 minutes')]);
        $this->enqueue($queue, ['priority' => 0, 'dueAt' => new \DateTimeImmutable('+1 hour')]);
        $this->enqueue($queue, [], $this->otherLane);

        $first = $queue->claim($this->lane, 'w1', 2);
        $rest = $queue->claim($this->lane, 'w1');

        $this->assertSame([$urgent['id'], $earlier['id']], array_column($first, 'id'));
        $this->assertSame([$later['id']], array_column($rest, 'id'));
        $this->assertSame('w1', $first[0]['leaseOwner']);
    }

    /**
     * The claim's candidate query is served by the partial index on queued jobs.
     *
     * @return void
     */
    public function testClaimUsesThePartialIndex()
    {
        $this->db->begin();
        $this->db->execute('SET LOCAL enable_seqscan = off');
        $plan = $this->db->fetchAll(
            'EXPLAIN ' . PostgresJobQueue::CLAIM_CANDIDATES,
            Enum::FETCH_NUM,
            [$this->lane, 1.0, '{}', 1, 1.0, '{}', 1, '[]', 10]
        );
        $this->db->rollback();

        $this->assertStringContainsString('jobs_claim', implode("\n", array_column($plan, 0)));
    }

    /**
     * Only the worker holding a job renews, completes or releases it; succeeding records the attempt, releasing
     * gives the attempt back and cancelling ends the lease.
     *
     * @return void
     */
    public function testLeaseLifecycle()
    {
        $queue = $this->queue();
        $job = $this->enqueue($queue);
        $queue->claim($this->lane, 'w1');

        $this->assertFalse($queue->renewLease($job['id'], 'w2'));
        $this->assertTrue($queue->renewLease($job['id'], 'w1'));
        $this->assertFalse($queue->release($job['id'], 'w2'));
        $this->assertTrue($queue->release($job['id'], 'w1'));
        $this->assertSame(1, $this->jobCount('id = ? AND status = \'queued\' AND attempts = 0', [$job['id']]));

        $queue->claim($this->lane, 'w2');
        $this->db->begin();
        $this->assertFalse($queue->succeed($job['id'], 'w1', new \DateTimeImmutable()));
        $this->assertTrue($queue->succeed($job['id'], 'w2', new \DateTimeImmutable('-3 seconds')));
        $this->db->commit();
        $attempt = $this->db->fetchOne(
            'SELECT attempt, outcome, "durationMs" FROM job_attempts WHERE "jobId" = ?',
            Enum::FETCH_ASSOC,
            [$job['id']]
        );
        $this->assertSame(1, (int) $attempt['attempt']);
        $this->assertSame('succeeded', $attempt['outcome']);
        $this->assertGreaterThanOrEqual(2000, (int) $attempt['durationMs']);
        $this->assertFalse($queue->cancel($job['id']), 'a finished job cannot be cancelled');

        $leased = $this->enqueue($queue);
        $queue->claim($this->lane, 'w1');
        $this->assertTrue($queue->cancel($leased['id']));
        $this->assertFalse($queue->renewLease($leased['id'], 'w1'), 'the worker learns of the cancel');
        $this->db->begin();
        $this->assertFalse($queue->succeed($leased['id'], 'w1', new \DateTimeImmutable()));
        $this->db->commit();
    }

    /**
     * A job queued without its own maxAttempts takes its kind's from the configuration.
     *
     * @return void
     */
    public function testMaxAttemptsDefaultsToTheKindsConfiguration()
    {
        $queue = $this->queue(['retry' => ['maxAttempts' => 6, 'byKind' => ['test.job' => ['maxAttempts' => 4]]]]);

        $this->assertSame(4, (int) $this->enqueue($queue)['maxAttempts']);
        $this->assertSame(2, (int) $this->enqueue($queue, ['maxAttempts' => 2])['maxAttempts']);
    }

    /**
     * A retryable failure records the attempt and queues the job again at its backoff; when the attempts run out the
     * job is dead, keeping its last error and every attempt row.
     *
     * @return void
     */
    public function testRetryThenDeadKeepsLastErrorAndEveryAttempt()
    {
        $queue = $this->queue([], function (int $max) {
            return 0;
        });
        $job = $this->enqueue($queue, ['maxAttempts' => 2]);

        $queue->claim($this->lane, 'w1');
        $this->assertNull($queue->fail($job['id'], 'w2', new \DateTimeImmutable(), new RetryableJobError('x')));
        $first = $queue->fail($job['id'], 'w1', new \DateTimeImmutable('-1 second'), new RetryableJobError('timeout'));
        $this->assertSame('queued', $first->status());
        $row = $this->job($job['id']);
        $this->assertSame('queued', $row['status']);
        $this->assertSame(1, (int) $row['attempts']);
        $this->assertSame('timeout', $row['lastError']);
        $this->assertNull($row['leaseOwner']);
        $this->assertNull($row['finishedAt']);

        $this->assertCount(1, $queue->claim($this->lane, 'w1'), 'a zero backoff is due at once');
        $last = $queue->fail($job['id'], 'w1', new \DateTimeImmutable(), new \RuntimeException('connection reset'));
        $this->assertTrue($last->isDead());
        $row = $this->job($job['id']);
        $this->assertSame('dead', $row['status']);
        $this->assertSame('RuntimeException: connection reset', $row['lastError']);
        $this->assertNotNull($row['finishedAt']);
        $this->assertNull($row['leaseExpiresAt']);
        $this->assertFalse($queue->renewLease($job['id'], 'w1'));

        $attempts = $this->attempts($job['id']);
        $this->assertSame([1, 2], array_map('intval', array_column($attempts, 'attempt')));
        $this->assertSame(['failed', 'failed'], array_column($attempts, 'outcome'));
        $this->assertSame(['retryable', 'retryable'], array_column($attempts, 'errorClass'));
        $this->assertSame(['timeout', 'RuntimeException: connection reset'], array_column($attempts, 'error'));
        $this->assertGreaterThanOrEqual(1000, (int) $attempts[0]['durationMs']);
    }

    /**
     * A retry with a backoff is not claimed before it is due; a non-retryable failure is dead at once.
     *
     * @return void
     */
    public function testBackoffDelaysTheRetryAndNonRetryableIsDead()
    {
        $queue = $this->queue([], function (int $max) {
            return $max;
        });
        $retried = $this->enqueue($queue);
        $mapping = $this->enqueue($queue);
        $queue->claim($this->lane, 'w1');

        $queue->fail($retried['id'], 'w1', new \DateTimeImmutable(), new RetryableJobError('503'));
        $queue->fail($mapping['id'], 'w1', new \DateTimeImmutable(), new NonRetryableJobError('no such field'));

        $this->assertSame([], $queue->claim($this->lane, 'w1'), 'the retry is due in 2 s and the other is dead');
        $this->assertSame(1, $this->jobCount(
            'id = ? AND status = \'queued\' AND "dueAt" > (now() AT TIME ZONE \'UTC\') + interval \'1 second\'',
            [$retried['id']]
        ));
        $dead = $this->job($mapping['id']);
        $this->assertSame('dead', $dead['status']);
        $this->assertSame('no such field', $dead['lastError']);
        $this->assertSame('non_retryable', $this->attempts($mapping['id'])[0]['errorClass']);
    }

    /**
     * A rate-limited attempt queues the job when Retry-After says and gives the attempt back, so it does not count
     * towards maxAttempts.
     *
     * @return void
     */
    public function testRateLimitedGivesTheAttemptBack()
    {
        $queue = $this->queue();
        $job = $this->enqueue($queue, ['maxAttempts' => 1]);
        $queue->claim($this->lane, 'w1');

        $failure = $queue->fail($job['id'], 'w1', new \DateTimeImmutable(), new RateLimitedJobError('429', '0'));

        $this->assertSame('queued', $failure->status());
        $this->assertSame(0, (int) $this->job($job['id'])['attempts']);
        $this->assertSame('rate_limited', $this->attempts($job['id'])[0]['outcome']);
        $this->assertCount(0, $queue->claim($this->lane, 'w1'), 'Retry-After: 0 still waits the backoff base');

        // Once the wait is over, the job runs again: its only attempt is unused.
        $this->db->execute('UPDATE jobs SET "dueAt" = "dueAt" - interval \'1 minute\' WHERE id = ?', [$job['id']]);
        $this->assertCount(1, $queue->claim($this->lane, 'w1'), 'the job runs again; its only attempt is unused');
    }

    /**
     * Recording a failure commits its own transaction, so it refuses to run inside one.
     *
     * @return void
     */
    public function testFailRefusesAnOpenTransaction()
    {
        $this->db->begin();
        $this->expectException(\LogicException::class);
        $this->queue()->fail('job', 'w1', new \DateTimeImmutable(), new RetryableJobError('x'));
    }

    /**
     * A replay queues a dead job again under its idempotency key, due now with no attempts, and keeps its history; it
     * refuses a job that is not dead and a key a live job holds.
     *
     * @return void
     */
    public function testReplayQueuesADeadJobAgain()
    {
        $queue = $this->queue();
        $job = $this->enqueue($queue, ['idempotencyKey' => $this->lane . ':replay', 'maxAttempts' => 1]);
        $this->assertFalse($queue->replay($job['id']), 'a queued job is not replayed');
        $queue->claim($this->lane, 'w1');
        $this->assertTrue($queue->fail($job['id'], 'w1', new \DateTimeImmutable(), new \RuntimeException('down'))->isDead());

        $live = $this->enqueue($queue, ['idempotencyKey' => $this->lane . ':replay']);
        $this->assertFalse($queue->replay($job['id']), 'a live job holds the key');
        $this->assertTrue($queue->cancel($live['id']));

        $this->assertTrue($queue->replay($job['id']));
        $row = $this->job($job['id']);
        $this->assertSame('queued', $row['status']);
        $this->assertSame(0, (int) $row['attempts']);
        $this->assertSame($this->lane . ':replay', $row['idempotencyKey']);
        $this->assertNull($row['finishedAt']);
        $this->assertNull($row['leaseOwner']);
        $this->assertSame('RuntimeException: down', $row['lastError']);
        $this->assertCount(1, $this->attempts($job['id']), 'the attempt history stays');
        $this->assertSame($job['id'], $queue->claim($this->lane, 'w2')[0]['id'], 'the replay is due now');
    }

    /**
     * A replayed job gets a fresh retry window: a failure after the replay retries even when its first life started
     * longer ago than the window.
     *
     * @return void
     */
    public function testReplayStartsAFreshRetryWindow()
    {
        $queue = $this->queue(['retry' => ['windowSeconds' => 60]], function (int $max) {
            return 0;
        });
        $job = $this->enqueue($queue, ['maxAttempts' => 1]);
        $queue->claim($this->lane, 'w1');
        $old = new \DateTimeImmutable('-1 hour');
        $this->assertTrue($queue->fail($job['id'], 'w1', $old, new RetryableJobError('down'))->isDead());

        $this->db->execute('UPDATE jobs SET "maxAttempts" = 3 WHERE id = ?', [$job['id']]);
        $this->assertTrue($queue->replay($job['id']));
        $queue->claim($this->lane, 'w1');
        $first = $queue->fail($job['id'], 'w1', new \DateTimeImmutable(), new RetryableJobError('again'));
        $this->assertSame('queued', $first->status(), 'the replay retries');

        $queue->claim($this->lane, 'w1');
        $second = $queue->fail($job['id'], 'w1', new \DateTimeImmutable(), new RetryableJobError('again'));
        $this->assertSame('queued', $second->status(), 'the window runs from the replay, not the first life');
    }

    /**
     * Two dead jobs of one idempotency key: replaying one refuses the other while the first is live.
     *
     * @return void
     */
    public function testReplayRefusesAKeyAReplayHolds()
    {
        $queue = $this->queue();
        $key = $this->lane . ':twice';
        $ids = [];
        foreach ([1, 2] as $n) {
            $job = $this->enqueue($queue, ['idempotencyKey' => $key, 'maxAttempts' => 1]);
            $queue->claim($this->lane, 'w1');
            $queue->fail($job['id'], 'w1', new \DateTimeImmutable(), new \RuntimeException('down'));
            $ids[] = $job['id'];
        }

        $this->assertTrue($queue->replay($ids[0]));
        $this->assertFalse($queue->replay($ids[1]), 'the replayed job holds the key');
        $this->assertSame('dead', $this->job($ids[1])['status']);
    }

    /**
     * Cancelling a run's jobs cancels its queued jobs and flags its leased ones, inside the caller's transaction;
     * other runs' jobs are left alone.
     *
     * @return void
     */
    public function testCancelRunJobsCancelsQueuedAndFlagsLeased()
    {
        $queue = $this->queue();
        $runId = create_guid();
        $leased = $this->enqueue($queue, ['runId' => $runId]);
        $queue->claim($this->lane, 'w1');
        $queued = $this->enqueue($queue, ['runId' => $runId]);
        $other = $this->enqueue($queue, ['runId' => create_guid()]);

        try {
            $queue->cancelRunJobs($runId);
            $this->fail('cancelRunJobs needs a transaction');
        } catch (\LogicException $expected) {
            $this->assertFalse($queue->cancelRequested($leased['id']));
        }
        $this->db->begin();
        $queue->cancelRunJobs($runId);
        $this->db->commit();

        $this->assertSame('cancelled', $this->job($queued['id'])['status']);
        $this->assertTrue($queue->cancelRequested($queued['id']));
        $this->assertSame('leased', $this->job($leased['id'])['status'], 'a leased job finishes');
        $this->assertNotNull($this->job($leased['id'])['cancelRequestedAt']);
        $this->assertTrue($queue->cancelRequested($leased['id']));
        $this->assertTrue($queue->renewLease($leased['id'], 'w1'), 'the worker still holds a flagged job');
        $this->assertSame('queued', $this->job($other['id'])['status']);
        $this->assertFalse($queue->cancelRequested($other['id']));
    }

    /**
     * A claim commits its own transaction, so it refuses to run inside one.
     *
     * @return void
     */
    public function testClaimRefusesAnOpenTransaction()
    {
        $this->db->begin();
        $this->expectException(\LogicException::class);
        $this->queue()->claim($this->lane, 'w1');
    }

    /**
     * Under pressure a claim runs with a cap factor: a key capped at 2 gets 1, a key capped at 1 still gets 1, and a
     * factor of 1 changes nothing.
     *
     * @return void
     */
    public function testCapFactorHalvesTheCapsButKeepsOne()
    {
        $queue = $this->queue();
        $busy = $this->lane . ':busy';
        $single = $this->lane . ':single';
        $this->db->begin();
        $queue->setKeyCap($busy, 2);
        $queue->setKeyCap($single, 1);
        $this->db->commit();
        for ($i = 0; $i < 3; $i++) {
            $this->enqueue($queue, ['concurrencyKey' => $busy]);
            $this->enqueue($queue, ['concurrencyKey' => $single]);
        }

        $claimed = $queue->claim($this->lane, 'w1', null, 0.5);
        $keys = array_count_values(array_column($claimed, 'concurrencyKey'));
        $this->assertSame([$busy => 1, $single => 1], $keys);
        $this->assertSame([], $queue->claim($this->lane, 'w1', null, 0.5));

        $more = $queue->claim($this->lane, 'w2');
        $this->assertSame([$busy], array_column($more, 'concurrencyKey'));
    }

    /**
     * @return void
     */
    public function testCapFactorMustBeAboveZeroAndAtMostOne()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->queue()->claim($this->lane, 'w1', null, 1.5);
    }

    /**
     * At the ceiling a bulk job is refused and nothing is queued; below it, or on another lane, it is queued.
     *
     * @return void
     */
    public function testBulkEnqueueIsRefusedAtTheQueueCeiling()
    {
        $load = $this->createMock(CoreLoadReader::class);
        $load->method('queuedJobs')->willReturnOnConsecutiveCalls(4, 5);
        $limits = $this->createMock(LimitResolver::class);
        $limits->method('effective')->with('queue.ceiling')->willReturn(5);
        $config = new RuntimeConfig(['lanes' => [$this->lane, 'bulk', 'interactive'], 'reservedLanes' => ['interactive']]);
        $queue = new PostgresJobQueue($this->db, $config, null, new QueueCeiling($load, $limits));
        $key = $this->lane . ':bulk';

        $this->enqueue($queue, ['idempotencyKey' => $key . ':1'], 'bulk');
        $this->enqueue($queue, ['idempotencyKey' => $this->lane . ':other'], $this->lane);

        $this->db->begin();
        try {
            $queue->enqueue(new NewJob('bulk', 'test.job', [], ['idempotencyKey' => $key . ':2']));
            $this->fail('The bulk job should have been refused.');
        } catch (QueueCeilingReached $e) {
            $this->assertStringContainsString('ceiling of 5', $e->getMessage());
        } finally {
            $this->db->rollback();
        }
        $this->assertSame(0, $this->jobCount('"idempotencyKey" = ?', [$key . ':2']));
        $this->db->execute('DELETE FROM jobs WHERE "idempotencyKey" = ?', [$key . ':1']);
    }

    /**
     * @param array $config Overrides of the test configuration
     * @param callable|null $random The failure policy's jitter; random by default
     * @return PostgresJobQueue
     */
    private function queue(array $config = [], ?callable $random = null): PostgresJobQueue
    {
        $config = new RuntimeConfig($config + [
            'lanes' => [$this->lane, $this->otherLane, 'interactive'],
            'reservedLanes' => ['interactive'],
        ]);

        return new PostgresJobQueue($this->db, $config, new JobFailurePolicy($config, $random));
    }

    /**
     * @param string $id
     * @return array The job's row
     */
    private function job(string $id): array
    {
        return $this->db->fetchOne('SELECT * FROM jobs WHERE id = ?', Enum::FETCH_ASSOC, [$id]);
    }

    /**
     * @param string $id
     * @return array[] The job's attempt rows, in attempt order
     */
    private function attempts(string $id): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM job_attempts WHERE "jobId" = ? ORDER BY attempt, "startedAt"',
            Enum::FETCH_ASSOC,
            [$id]
        );
    }

    /**
     * Queue a job of the test in its own transaction.
     *
     * @param PostgresJobQueue $queue
     * @param array $options
     * @param string|null $lane
     * @return array
     */
    private function enqueue(PostgresJobQueue $queue, array $options = [], ?string $lane = null): array
    {
        $this->db->begin();
        $job = $queue->enqueue(new NewJob($lane ?? $this->lane, 'test.job', ['n' => 1], $options));
        $this->db->commit();

        return $job;
    }

    /**
     * @param string $where
     * @param array $bind
     * @return int
     */
    private function jobCount(string $where, array $bind): int
    {
        return (int) $this->db->fetchColumn('SELECT COUNT(*) FROM jobs WHERE ' . $where, $bind);
    }

    /**
     * The lanes of this test that the listener was woken for.
     *
     * @param \PDO $listener
     * @return string[]
     */
    private function notifications(\PDO $listener): array
    {
        $lanes = [];
        while ($notification = $this->nextNotification($listener)) {
            if (in_array($notification['payload'], [$this->lane, $this->otherLane], true)) {
                $lanes[] = $notification['payload'];
            }
        }

        return $lanes;
    }

    /**
     * A connection of its own to LISTEN on, as Pdo\Pgsql where the runtime has it (PHP 8.4+).
     *
     * @return \PDO
     */
    private function listener(): \PDO
    {
        $config = $GLOBALS['settings']['database'];
        $dsn = 'pgsql:host=' . $config['host'] . ';dbname=' . $config['dbname']
            . (empty($config['port']) ? '' : ';port=' . $config['port']);

        return method_exists(\PDO::class, 'connect')
            ? \PDO::connect($dsn, $config['username'], $config['password'])
            : new \PDO($dsn, $config['username'], $config['password']);
    }

    /**
     * @param \PDO $listener
     * @return array|false The next notification within 200 ms, or false
     */
    private function nextNotification(\PDO $listener)
    {
        return $listener instanceof \Pdo\Pgsql
            ? $listener->getNotify(\PDO::FETCH_ASSOC, 200)
            : $listener->pgsqlGetNotify(\PDO::FETCH_ASSOC, 200);
    }
}
