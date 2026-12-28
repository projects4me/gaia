<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Capacity\CostProfiler;
use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Execution\ConnectionKeyHolds;
use Gaia\Libraries\Integrations\Execution\DeliveryText;
use Gaia\Libraries\Integrations\Execution\ExecuteRequest;
use Gaia\Libraries\Integrations\Execution\ExecuteResult;
use Gaia\Libraries\Integrations\Execution\ExecuteStepResumer;
use Gaia\Libraries\Integrations\Execution\IntegrationExecuteJob;
use Gaia\Libraries\Integrations\Execution\IntegrationExecution;
use Gaia\Libraries\Integrations\Links\LinkSubject;
use Gaia\Libraries\Runtime\Handlers\IntegrationExecuteHandler;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\LeaseReaper;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\Worker;
use Gaia\Libraries\Runtime\WorkerSignals;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Db\Enum;
use Phalcon\Logger\Adapter\Stream as StreamAdapter;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the integration.execute job (Integrations D-006) on the test database: a worker runs the job
 * with the fake connector, so the runtime's retries, the deliveries written after a rollback and the connection's
 * health are the real ones. Each test uses a lane of its own and deletes its jobs, connections and deliveries.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationExecutionTest extends TestCase
{
    private $control;
    private $work;
    private $app;
    private ?\Gaia\Libraries\Integrations\IntegrationLog $log = null;
    private string $lane;
    private SettingsCipher $cipher;
    private RecordingStepResumer $resumer;
    private array $connections = [];
    private int $retryBaseSeconds = 86400;
    private array $accounts = [];
    private bool $profiled = false;

    protected function setUp(): void
    {
        $di = \Phalcon\Di\Di::getDefault();
        $this->control = $di->get('db');
        $this->work = $di->get('db');
        $this->app = $di->get('db');
        $this->lane = 'ti' . substr(md5(uniqid('', true)), 0, 12);
        $this->cipher = new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $this->resumer = new RecordingStepResumer($this->work);
    }

    protected function tearDown(): void
    {
        foreach ([$this->control, $this->work, $this->app] as $db) {
            if ($db->isUnderTransaction()) {
                $db->rollback();
            }
        }
        if ($this->profiled) {
            $this->app->execute(
                'DELETE FROM cost_profiles WHERE "subjectType" = ? AND "subjectKey" = ?',
                [CostProfiler::SUBJECT_OPERATION, FakeConnector::KEY . ':get_item']
            );
        }
        foreach ($this->accounts as $account) {
            $this->app->execute('DELETE FROM integration_rate_buckets WHERE "key" = ?', ['fake-account:' . $account]);
        }
        foreach ($this->connections as $id) {
            $this->app->execute('DELETE FROM runtime_keys WHERE "key" = ?', [IntegrationExecuteJob::concurrencyKey($id)]);
            $this->app->execute('DELETE FROM integration_rate_buckets WHERE "key" = ?', ['connection:' . $id]);
            $this->app->execute('DELETE FROM integration_deliveries WHERE "connectionId" = ?', [$id]);
            $this->app->execute('DELETE FROM integration_links WHERE "connectionId" = ?', [$id]);
            $this->app->execute('DELETE FROM system_notification_recipients WHERE "systemNotificationId" IN (SELECT id FROM system_notifications WHERE "relatedId" = ?)', [$id]);
            $this->app->execute('DELETE FROM system_notifications WHERE "relatedId" = ?', [$id]);
            $this->app->execute('DELETE FROM integration_connections WHERE id = ?', [$id]);
        }
        $this->app->execute('DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE lane = ?)', [$this->lane]);
        $this->app->execute('DELETE FROM jobs WHERE lane = ?', [$this->lane]);
        foreach ([$this->control, $this->work, $this->app] as $db) {
            $db->close();
        }
    }

    /**
     * A call that returns writes a succeeded delivery, resets the failure streak and resumes the step with the output,
     * with the job's success. The connector gets the decrypted token, the idempotency key and the job's traceparent.
     */
    public function testASuccessfulCallIsRecordedAndResumesTheStep()
    {
        $connection = $this->connection(['failureStreak' => 3]);
        $job = $this->enqueue(new ExecuteRequest($connection, 'create_item', ['name' => 'a'], 'key-1', 'step-1'));

        $this->drain();

        $this->assertSame('succeeded', $this->job($job)['status']);
        $deliveries = $this->deliveries($connection);
        $this->assertCount(1, $deliveries);
        $this->assertSame(
            ['jobId' => $job, 'attempt' => 1, 'operation' => 'create_item', 'outcome' => 'succeeded', 'errorClass' => null],
            array_intersect_key($deliveries[0], array_flip(['jobId', 'attempt', 'operation', 'outcome', 'errorClass']))
        );
        $this->assertSame('step-1', $deliveries[0]['stepId'], 'the delivery names the step that made the call');
        $this->assertSame(0, (int) $this->row($connection)['failureStreak']);
        $this->assertSame([['step-1', ExecuteResult::SUCCEEDED, ['id' => 'item-a'], null, true]], $this->resumer->calls);
    }

    /**
     * One integration.call line per attempt, with the call's fields and no secret, body or header.
     */
    public function testEachAttemptWritesOneCallLineWithoutSecrets()
    {
        $lines = new \ArrayObject();
        $logger = $this->createMock(\Phalcon\Logger\LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function ($message, $context) use ($lines) {
            $lines[] = [$message, $context];
        });
        $this->log = new \Gaia\Libraries\Integrations\IntegrationLog($logger);
        $connection = $this->connection();
        $this->enqueue(new ExecuteRequest($connection, 'create_item', ['name' => 'a'], 'key-1', 'step-1'));

        $this->drain();

        $this->assertCount(1, $lines);
        [$message, $context] = $lines[0];
        $this->assertSame('integration.call', $message);
        $this->assertSame(['event', 'connector', 'operation', 'connection_id', 'outcome', 'duration_ms'], array_slice(array_keys($context), 0, 6));
        $this->assertSame([FakeConnector::KEY, 'create_item', $connection, 'ok'], [$context['connector'], $context['operation'], $context['connection_id'], $context['outcome']]);
        $this->assertStringNotContainsString(FakeConnector::VALID_TOKEN, json_encode($context));
        $this->assertStringNotContainsString('key-1', json_encode($context));
    }

    /**
     * A failed attempt still writes exactly one line, with the failure's class, the HTTP status and the Retry-After.
     */
    public function testAFailedAttemptWritesOneCallLineWithItsClassStatusAndRetryAfter()
    {
        $lines = new \ArrayObject();
        $logger = $this->createMock(\Phalcon\Logger\LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function ($message, $context) use ($lines) {
            $lines[] = $context;
        });
        $this->log = new \Gaia\Libraries\Integrations\IntegrationLog($logger);
        $connection = $this->connection();
        $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 429, 'retryAfter' => '30'], null, 'step-1'));

        $this->drain();

        $this->assertCount(1, $lines);
        $this->assertSame(429, $lines[0]['http_status']);
        $this->assertSame('30', (string) $lines[0]['retry_after']);
        $this->assertNotSame('ok', $lines[0]['outcome']);
        $this->assertSame(\Gaia\Libraries\Runtime\JobError::RATE_LIMITED, $lines[0]['outcome']);
    }

    /**
     * A declared business outcome is a result, not an error: recorded as such, never retried.
     */
    public function testABusinessOutcomeIsAResult()
    {
        $connection = $this->connection();
        $job = $this->enqueue(new ExecuteRequest($connection, 'create_item', ['name' => 'a', 'exists' => true], null, 'step-1'));

        $this->drain();

        $this->assertSame('succeeded', $this->job($job)['status']);
        $delivery = $this->deliveries($connection)[0];
        $this->assertSame(['business_outcome', 'already_exists'], [$delivery['outcome'], $delivery['businessOutcome']]);
        $this->assertSame([['step-1', ExecuteResult::BUSINESS_OUTCOME, ['id' => 'item-a'], null, true]], $this->resumer->calls);
    }

    /**
     * Acceptance: a retryable failure is retried with backoff, a delivery row exists per attempt, and once the last
     * attempt fails the job is dead and the step is resumed with the failure, once.
     */
    public function testARetryableFailureIsRetriedWithBackoffAndRecordedPerAttempt()
    {
        $connection = $this->connection();
        $job = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 503], null, 'step-1'), 2);

        $this->drain();

        $row = $this->job($job);
        $this->assertSame('queued', $row['status']);
        $this->assertGreaterThan(time() + 60, strtotime($row['dueAt'] . ' UTC'), 'retried after a backoff');
        $this->assertCount(1, $this->deliveries($connection));
        $this->assertSame([], $this->resumer->calls, 'a retried attempt resumes nothing');

        $this->app->execute('UPDATE jobs SET "dueAt" = (now() AT TIME ZONE \'UTC\') WHERE id = ?', [$job]);
        $this->drain();

        $this->assertSame('dead', $this->job($job)['status']);
        $deliveries = $this->deliveries($connection);
        $this->assertSame([1, 2], array_map('intval', array_column($deliveries, 'attempt')));
        $this->assertSame(['retryable', 'retryable'], array_column($deliveries, 'errorClass'));
        $this->assertSame([503, 503], array_map('intval', array_column($deliveries, 'httpStatus')));
        $this->assertSame('Fake system answered 503.', $deliveries[1]['error']);
        $this->assertSame(['step-1', 'step-1'], array_column($deliveries, 'stepId'), 'each failed attempt names its step');
        $this->assertSame([['step-1', ExecuteResult::FAILED, [], 'retryable', true]], $this->resumer->calls);
        $this->assertSame('active', $this->row($connection)['status'], 'a retryable failure does not mark the connection');
    }

    /**
     * Acceptance: a 401 needs attention: the job is dead at once, the connection is marked needs_attention with one
     * more failure, and the delivery is kept although the attempt rolled back.
     */
    public function testA401MarksTheConnection()
    {
        $connection = $this->connection(['failureStreak' => 1]);
        $job = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 401]));

        $this->drain();

        $this->assertSame('dead', $this->job($job)['status']);
        $row = $this->row($connection);
        $this->assertSame(['needs_attention', 2], [$row['status'], (int) $row['failureStreak']]);
        $delivery = $this->deliveries($connection)[0];
        $this->assertSame(['failed', 'needs_attention', 401], [$delivery['outcome'], $delivery['errorClass'], (int) $delivery['httpStatus']]);
    }

    /**
     * A connection that needs attention, an unknown operation and a missing connection are refused without a call
     * (no delivery), as non-retryable, and the step is resumed with the failure.
     */
    public function testRefusesAConnectionNeedingAttentionAnUnknownOperationAndAMissingConnection()
    {
        $paused = $this->connection(['status' => 'needs_attention']);
        $active = $this->connection();
        $jobs = [
            $this->enqueue(new ExecuteRequest($paused, 'get_item', ['id' => 'x'], null, 'step-paused')),
            $this->enqueue(new ExecuteRequest($active, 'delete_item', [], null, 'step-unknown')),
            $this->enqueue(new ExecuteRequest(create_guid(), 'get_item', [], null, 'step-missing')),
        ];

        $this->drain();

        foreach ($jobs as $job) {
            $this->assertSame('dead', $this->job($job)['status']);
        }
        $this->assertSame("Integration connection {$paused} is needs_attention, not active.", $this->job($jobs[0])['lastError']);
        $this->assertSame('Connector fake 1 has no operation delete_item.', $this->job($jobs[1])['lastError']);
        $this->assertSame([], $this->deliveries($paused));
        $this->assertSame([], $this->deliveries($active));
        $this->assertEqualsCanonicalizing(
            ['step-paused', 'step-unknown', 'step-missing'],
            array_column($this->resumer->calls, 0)
        );
        $this->assertSame(['non_retryable'], array_values(array_unique(array_column($this->resumer->calls, 3))));
    }

    /**
     * Acceptance (D-009): five failed calls in a row open the circuit: the connection's key is held for the first
     * backoff with a cap of 1, and a job queued meanwhile waits, uncalled and unfailed.
     */
    public function testFiveFailuresOpenTheCircuitAndHoldTheJobs()
    {
        $connection = $this->openCircuit();

        $row = $this->row($connection);
        $this->assertSame(['open', 5, 1], [$row['circuitState'], (int) $row['failureStreak'], (int) $row['circuitOpenings']]);
        $retryIn = strtotime($row['circuitRetryAt'] . ' UTC') - time();
        $this->assertGreaterThan(50, $retryIn);
        $this->assertLessThanOrEqual(60, $retryIn);
        $key = $this->key($connection);
        $this->assertSame(['circuit_open', 1], [$key['reason'], (int) $key['cap']]);
        $this->assertSame(strtotime($row['circuitRetryAt'] . ' UTC'), strtotime($key['heldUntil'] . ' UTC'));

        $waiting = $this->enqueue(new ExecuteRequest($connection, 'create_item', ['name' => 'a'], null, 'step-waiting'));
        $this->drain();

        $job = $this->job($waiting);
        $this->assertSame(['queued', 0], [$job['status'], (int) $job['attempts']]);
        $this->assertCount(5, $this->deliveries($connection), 'the held job made no call');
        $this->assertSame([], $this->resumer->calls);
    }

    /**
     * Acceptance: once the backoff runs out exactly one probe runs; when it fails the circuit opens again with the
     * doubled backoff and the other job keeps waiting.
     */
    public function testAfterTheBackoffOneProbeRunsAndAFailedProbeReopens()
    {
        $connection = $this->openCircuit();
        $probe = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 503]), 1);
        $other = $this->enqueue(new ExecuteRequest($connection, 'create_item', ['name' => 'a']));
        $this->backoffRunsOut($connection);

        $this->drain();

        $this->assertSame('dead', $this->job($probe)['status']);
        $this->assertSame(['queued', 0], [$this->job($other)['status'], (int) $this->job($other)['attempts']]);
        $this->assertCount(6, $this->deliveries($connection), 'one probe call');
        $row = $this->row($connection);
        $this->assertSame(['open', 6, 2], [$row['circuitState'], (int) $row['failureStreak'], (int) $row['circuitOpenings']]);
        $retryIn = strtotime($row['circuitRetryAt'] . ' UTC') - time();
        $this->assertGreaterThan(110, $retryIn);
        $this->assertLessThanOrEqual(120, $retryIn);
        $this->assertSame('circuit_open', $this->key($connection)['reason']);
    }

    /**
     * Acceptance: a probe that succeeds closes the circuit, releases the key, restores its cap, and the queued jobs
     * run.
     */
    public function testASuccessfulProbeClosesTheCircuitAndTheQueuedJobsRun()
    {
        $connection = $this->openCircuit();
        $jobs = [
            $this->enqueue(new ExecuteRequest($connection, 'create_item', ['name' => 'a'])),
            $this->enqueue(new ExecuteRequest($connection, 'create_item', ['name' => 'b'])),
            $this->enqueue(new ExecuteRequest($connection, 'create_item', ['name' => 'c'])),
        ];
        $this->backoffRunsOut($connection);

        $this->drain();

        foreach ($jobs as $job) {
            $this->assertSame('succeeded', $this->job($job)['status']);
        }
        $row = $this->row($connection);
        $this->assertSame(['closed', 0, 0, null, null], [
            $row['circuitState'], (int) $row['failureStreak'], (int) $row['circuitOpenings'], $row['circuitOpenedAt'], $row['circuitRetryAt'],
        ]);
        $key = $this->key($connection);
        $this->assertNull($key['heldUntil'], 'the key is released; RuntimeKeyCapsTest covers the restored cap');
    }

    /**
     * Acceptance (D-009): the 40th failure in a row disables the connection, holds its key and notifies its owner once,
     * with the masked last error; the jobs that follow are held, so nothing notifies again.
     */
    public function testTheFortiethFailureDisablesTheConnectionAndNotifiesOnce()
    {
        $owner = create_guid();
        $connection = $this->connection(['failureStreak' => 39]);
        $this->app->execute('UPDATE integration_connections SET "ownerId" = ?, "circuitState" = \'open\' WHERE id = ?', [$owner, $connection]);
        $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 503]), 1);
        $this->drain();

        $row = $this->row($connection);
        $this->assertSame(['disabled', 'circuit', 40], [$row['status'], $row['disabledReason'], (int) $row['failureStreak']]);
        $this->assertNotNull($row['disabledAt']);
        $this->assertSame('connection_disabled', $this->key($connection)['reason']);

        $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 503]), 1);
        $this->drain();

        $notices = $this->app->fetchAll(
            'SELECT n.description, r."userId" FROM system_notifications n JOIN system_notification_recipients r'
            . ' ON r."systemNotificationId" = n.id WHERE n."relatedId" = ?',
            Enum::FETCH_ASSOC,
            [$connection]
        );
        $this->assertCount(1, $notices);
        $this->assertSame($owner, $notices[0]['userId']);
        $this->assertStringContainsString('disabled after 40 consecutive failures', $notices[0]['description']);
        $this->assertStringContainsString('Last error:', $notices[0]['description']);
        $this->assertCount(1, $this->deliveries($connection), 'the disabled connection made no further call');
    }

    /**
     * Acceptance: a rate-limited call never counts toward the circuit.
     */
    public function testARateLimitedCallNeverCounts()
    {
        $connection = $this->connection(['failureStreak' => 4]);
        $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 429, 'retryAfter' => '30']), 1);

        $this->drain();

        $row = $this->row($connection);
        $this->assertSame(['closed', 4], [$row['circuitState'], (int) $row['failureStreak']]);
        $this->assertNull($this->key($connection)['heldUntil'], 'nothing held');
    }

    /**
     * Integrations D-011: with a bucket of 2 per minute the third call is re-queued for the remaining time, makes no
     * call and no delivery and is not counted on the circuit; it runs once the bucket has refilled.
     */
    public function testTheThirdCallOfATwoPerMinuteBucketWaitsAndRunsAfterTheRefill()
    {
        $this->retryBaseSeconds = 1;
        $connection = $this->connection();
        $ids = [];
        foreach (['a', 'b', 'c'] as $id) {
            $ids[] = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => $id]), 5);
        }

        $this->drain(true, RateLimitedFakeConnector::class);

        $this->assertSame(['succeeded', 'succeeded', 'queued'], array_map(fn ($id) => $this->job($id)['status'], $ids));
        $third = $this->job($ids[2]);
        $wait = strtotime($third['dueAt'] . ' UTC') - time();
        $this->assertGreaterThan(20, $wait);
        $this->assertLessThanOrEqual(31, $wait);
        $this->assertCount(2, $this->deliveries($connection));
        $this->assertSame(['closed', 0], [$this->row($connection)['circuitState'], (int) $this->row($connection)['failureStreak']]);

        $this->app->execute('UPDATE integration_rate_buckets SET "refilledAt" = "refilledAt" - interval \'1 minute\' WHERE "key" = ?', ['connection:' . $connection]);
        $this->app->execute('UPDATE jobs SET "dueAt" = now() AT TIME ZONE \'UTC\' WHERE id = ?', [$ids[2]]);
        $this->drain(true, RateLimitedFakeConnector::class);

        $this->assertSame('succeeded', $this->job($ids[2])['status']);
        $this->assertCount(3, $this->deliveries($connection));
    }

    /**
     * Two connections of one remote account draw from the same bucket.
     */
    public function testConnectionsOfOneRemoteAccountShareTheBucket()
    {
        $this->retryBaseSeconds = 1;
        $shared = $this->accounts[] = 'acct-' . bin2hex(random_bytes(6));
        $apart = $this->accounts[] = 'acct-' . bin2hex(random_bytes(6));
        $first = $this->connection(['config' => ['account' => $shared]]);
        $second = $this->connection(['config' => ['account' => $shared]]);
        $other = $this->connection(['config' => ['account' => $apart]]);
        $ids = [];
        foreach ([$first, $first, $second, $other] as $i => $connection) {
            $ids[] = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => (string) $i]), 5);
        }

        $this->drain(true, SharedRateLimitFakeConnector::class);

        // Two of the three calls to the shared account went through, whichever connection they came from; the third waits.
        $statuses = array_map(fn ($id) => $this->job($id)['status'], $ids);
        $counts = array_count_values(array_slice($statuses, 0, 3));
        ksort($counts);
        $this->assertSame(['queued' => 1, 'succeeded' => 2], $counts);
        $this->assertSame('succeeded', $statuses[3]);
        // The account's bucket holds less than a token (what refilled between the two takes, a few millitokens on a slow
        // run), the other account's has one token spent, and no connection has its own.
        $this->assertLessThan(1000, $this->millitokens('fake-account:' . $shared));
        $this->assertSame(1000, $this->millitokens('fake-account:' . $apart));
        foreach ([$first, $second, $other] as $connection) {
            $this->assertNull($this->millitokens('connection:' . $connection));
        }
    }

    /**
     * The token is committed as it is taken: an attempt that fails after its request went out does not give it back.
     */
    public function testAFailedCallKeepsItsTokenSpent()
    {
        $connection = $this->connection();
        $job = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 503]), 5);

        $this->drain(true, RateLimitedFakeConnector::class);

        $this->assertSame('queued', $this->job($job)['status'], 'retried later');
        $this->assertSame(1000, $this->millitokens('connection:' . $connection));
    }

    /**
     * A job refused by an empty bucket waits queued and resumes nothing; its step is resumed once the call runs.
     */
    public function testARateLimitedJobKeepsItsStepWaiting()
    {
        $this->retryBaseSeconds = 1;
        $connection = $this->connection();
        $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'a']), 5);
        $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'b']), 5);
        $this->drain(true, RateLimitedFakeConnector::class);
        $waiting = $this->enqueue(new ExecuteRequest($connection, 'create_item', ['name' => 'c'], null, 'step-waiting'), 5);

        $this->drain(true, RateLimitedFakeConnector::class);

        $this->assertSame('queued', $this->job($waiting)['status']);
        $this->assertSame(0, (int) $this->job($waiting)['attempts'], 'the attempt is given back');
        $this->assertSame([], $this->resumer->calls);

        $this->app->execute('UPDATE integration_rate_buckets SET "refilledAt" = "refilledAt" - interval \'1 minute\' WHERE "key" = ?', ['connection:' . $connection]);
        $this->app->execute('UPDATE jobs SET "dueAt" = now() AT TIME ZONE \'UTC\' WHERE id = ?', [$waiting]);
        $this->drain(true, RateLimitedFakeConnector::class);

        $this->assertSame('succeeded', $this->job($waiting)['status']);
        $this->assertSame(['step-waiting'], array_column($this->resumer->calls, 0));
    }

    /**
     * A connector that declares no limit is not paced and leaves no bucket.
     */
    public function testAConnectorWithoutALimitIsNotPaced()
    {
        $connection = $this->connection();
        $ids = [];
        foreach (['a', 'b', 'c', 'd'] as $id) {
            $ids[] = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => $id]), 5);
        }

        $this->drain();

        $this->assertSame(array_fill(0, 4, 'succeeded'), array_map(fn ($id) => $this->job($id)['status'], $ids));
        $this->assertFalse($this->app->fetchOne('SELECT 1 FROM integration_rate_buckets WHERE "key" = ?', Enum::FETCH_ASSOC, ['connection:' . $connection]));
    }

    /**
     * Acceptance: a paused connection's job waits queued, not refused, holding the key for a short recheck; once the
     * connection is active again (the save syncs its hold) the job runs.
     */
    public function testAPausedConnectionsJobsWaitAndRunWhenItIsActiveAgain()
    {
        $connection = $this->connection(['status' => 'paused']);
        $job = $this->enqueue(new ExecuteRequest($connection, 'create_item', ['name' => 'a'], null, 'step-1'));

        $this->drain();

        $this->assertSame(['queued', 0], [$this->job($job)['status'], (int) $this->job($job)['attempts']]);
        $this->assertSame([], $this->deliveries($connection));
        $this->assertSame([], $this->resumer->calls);
        $key = $this->key($connection);
        $this->assertSame('connection_paused', $key['reason']);
        $this->assertLessThanOrEqual(time() + ConnectionKeyHolds::PAUSE_RECHECK_SECONDS, strtotime($key['heldUntil'] . ' UTC'));

        $this->app->execute('UPDATE integration_connections SET status = \'active\' WHERE id = ?', [$connection]);
        $this->holds()->sync([$connection]);
        $this->drain();

        $this->assertSame('succeeded', $this->job($job)['status']);
        $this->assertCount(1, $this->resumer->calls);
    }

    /**
     * A paused or disabled connection's saved state holds its key until it is saved active again; an open circuit's
     * until its retry time; a deleted connection's key is released.
     */
    public function testHoldsFollowTheConnectionsStatusAndCircuit()
    {
        $paused = $this->connection(['status' => 'disabled']);
        $deleted = $this->connection();
        $this->app->execute('UPDATE integration_connections SET deleted = true WHERE id = ?', [$deleted]);
        $this->holds()->sync([$paused, $deleted]);

        $this->assertSame('connection_disabled', $this->key($paused)['reason']);
        $this->assertGreaterThan(time() + 86400 * 365, strtotime($this->key($paused)['heldUntil'] . ' UTC'));
        $this->assertFalse($this->key($deleted));
    }

    /**
     * A call that ran out of time on its last attempt resumes the step with the class `timeout`, so the step can take
     * `error:timeout` (Workflows D-008, D-015); the runtime still recorded it as retryable.
     */
    public function testATimedOutCallResumesTheStepWithTheTimeoutClass()
    {
        $connection = $this->connection();
        $job = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x'], null, 'step-1'), 1);

        $this->drain(true, TimingOutFakeConnector::class);

        $this->assertSame('dead', $this->job($job)['status']);
        $this->assertSame('retryable', $this->deliveries($connection)[0]['errorClass']);
        $this->assertSame([['step-1', ExecuteResult::FAILED, [], ExecuteResult::TIMEOUT, true]], $this->resumer->calls);
    }

    /**
     * A job that names a step is refused while no step resumer is wired, before any call.
     */
    public function testAStepWithoutAResumerIsRefused()
    {
        $connection = $this->connection();
        $job = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x'], null, 'step-1'));

        $this->drain(false);

        $this->assertSame('dead', $this->job($job)['status']);
        $this->assertStringContainsString('no step resumer is wired', $this->job($job)['lastError']);
        $this->assertSame([], $this->deliveries($connection));
    }

    /**
     * The response the connector reports is kept with its request id, and its excerpt masks the connection's secrets.
     */
    public function testTheResponseExcerptMasksTheConnectionSecrets()
    {
        $connection = $this->connection();
        $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x']));

        $this->drain(true, RespondingFakeConnector::class);

        $delivery = $this->deliveries($connection)[0];
        $this->assertSame(['succeeded', 200, 'req-42'], [$delivery['outcome'], (int) $delivery['httpStatus'], $delivery['remoteRequestId']]);
        $this->assertNull($delivery['stepId'], 'a call made without a step stores a NULL stepId');
        $this->assertStringNotContainsString(FakeConnector::VALID_TOKEN, $delivery['responseExcerpt']);
        $this->assertStringContainsString('[REDACTED]', $delivery['responseExcerpt']);
    }

    /**
     * A failure whose message echoes a secret is kept masked on the delivery, the job and the step's result, and an
     * over-long remote request id is cut to fit its column.
     */
    public function testAFailureEchoingASecretIsMaskedEverywhere()
    {
        $connection = $this->connection();
        $job = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'echoFailure' => true], null, 'step-echo'));

        $this->drain(true, RespondingFakeConnector::class);

        $this->assertSame('dead', $this->job($job)['status']);
        $this->assertStringNotContainsString(FakeConnector::VALID_TOKEN, (string) $this->job($job)['lastError']);
        $delivery = $this->deliveries($connection)[0];
        $this->assertStringNotContainsString(FakeConnector::VALID_TOKEN, $delivery['error']);
        $this->assertLessThanOrEqual(255, mb_strlen($delivery['remoteRequestId']));
        $this->assertStringEndsWith(DeliveryText::TRUNCATED, $delivery['remoteRequestId']);
        $this->assertSame([['step-echo', ExecuteResult::FAILED, [], 'non_retryable', true]], $this->resumer->calls);
        $this->assertStringContainsString('[REDACTED]', (string) $this->resumer->errors[0]);
        $this->assertStringNotContainsString(FakeConnector::VALID_TOKEN, (string) $this->resumer->errors[0]);
    }

    /**
     * The job is built on the external lane with the connection's concurrency key, which config/runtime.php caps.
     */
    public function testTheJobUsesTheConnectionConcurrencyKey()
    {
        $job = IntegrationExecuteJob::newJob(new ExecuteRequest('c-1', 'get_item', [], 'k', 'step-1'), ['runId' => 'r-1']);

        $this->assertSame(['external', 'integration.execute', 'connection:c-1', 'step-1', 'r-1'], [
            $job->lane(), $job->kind(), $job->concurrencyKey(), $job->stepId(), $job->runId(),
        ]);
        $this->assertSame(
            ['connectionId' => 'c-1', 'operation' => 'get_item', 'input' => [], 'idempotencyKey' => 'k', 'stepId' => 'step-1'],
            json_decode($job->payload(), true)
        );
        $this->assertSame(1, RuntimeConfig::fromSettings()->concurrencyCap('connection:c-1'));
    }

    /**
     * Acceptance (Integrations D-012): a 429 halves the connection's adaptive cap from its cap of 4 to 2, then 1, and
     * never below 1; the claim then leases one of its jobs at a time.
     */
    public function testA429HalvesTheAdaptiveCapFromTheCap()
    {
        $connection = $this->connection();
        $queue = new PostgresJobQueue($this->app, $this->config());
        $queue->setKeyCap(IntegrationExecuteJob::concurrencyKey($connection), 4);

        $caps = [];
        for ($i = 0; $i < 3; $i++) {
            $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 429, 'retryAfter' => '30']), 1);
            $this->drain();
            $caps[] = (int) $this->key($connection)['adaptiveCap'];
        }

        $this->assertSame([2, 1, 1], $caps);
        $this->assertSame(4, (int) $this->key($connection)['cap'], 'the configured cap stays');
        for ($i = 0; $i < 3; $i++) {
            $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x']));
        }
        $this->assertCount(1, $queue->claim($this->lane, 'w-adaptive', 10), 'the claim keeps to the adaptive cap');
    }

    /**
     * Acceptance (Integrations D-012): every 10 healthy calls raise the adaptive cap by 1; at the cap it is removed, so
     * it never rises above it.
     */
    public function testHealthyCallsRaiseTheAdaptiveCapUpToTheCap()
    {
        $connection = $this->connection();
        $key = IntegrationExecuteJob::concurrencyKey($connection);
        $queue = new PostgresJobQueue($this->app, $this->config());
        $queue->setKeyCap($key, 4);
        $queue->halveAdaptiveCap($key);

        $calls = function (int $count) use ($connection) {
            for ($i = 0; $i < $count; $i++) {
                $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x' . $i]));
            }
            $this->drain();
        };
        $calls(9);
        $this->assertSame([2, 9], [(int) $this->key($connection)['adaptiveCap'], (int) $this->key($connection)['healthyStreak']]);
        $calls(1);
        $this->assertSame([3, 0], [(int) $this->key($connection)['adaptiveCap'], (int) $this->key($connection)['healthyStreak']]);
        $calls(10);
        $row = $this->key($connection);
        $this->assertNull($row['adaptiveCap'], 'at the cap the adaptive cap is removed');
        $this->assertSame(4, (int) $row['cap']);
        $calls(10);
        $this->assertNull($this->key($connection)['adaptiveCap'], 'healthy calls never raise it above the cap');
    }

    /**
     * Acceptance (Integrations D-012): a call that takes more than twice its operation's p95 halves the adaptive cap;
     * without a profile the same call is healthy.
     */
    public function testASlowCallHalvesTheAdaptiveCap()
    {
        $connection = $this->connection();
        $queue = new PostgresJobQueue($this->app, $this->config());
        $queue->setKeyCap(IntegrationExecuteJob::concurrencyKey($connection), 4);
        $queue->halveAdaptiveCap(IntegrationExecuteJob::concurrencyKey($connection));

        $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'sleepMs' => 30]));
        $this->drain();
        $this->assertSame([2, 1], [(int) $this->key($connection)['adaptiveCap'], (int) $this->key($connection)['healthyStreak']], 'no profile: healthy');

        $this->profiled = true;
        $this->app->execute(
            'INSERT INTO cost_profiles (id, "subjectType", "subjectKey", "p50DurationMs", "p95DurationMs", "sampleCount",'
            . ' "windowDays", "computedAt") VALUES (?, ?, ?, 1, 5, 5, 7, now())'
            . ' ON CONFLICT ("subjectType", "subjectKey") DO UPDATE SET "p95DurationMs" = 5',
            [create_guid(), CostProfiler::SUBJECT_OPERATION, FakeConnector::KEY . ':get_item']
        );
        $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'sleepMs' => 30]));
        $this->drain();
        $this->assertSame([1, 0], [(int) $this->key($connection)['adaptiveCap'], (int) $this->key($connection)['healthyStreak']]);
    }

    /**
     * Integrations D-012: the probe of an open circuit runs under the circuit's cap of 1, so a rate-limited probe
     * leaves the adaptive cap alone; halving it from 1 would keep the connection at 1 after the circuit closes.
     */
    public function testAProbeOfAnOpenCircuitIsNotJudged()
    {
        $connection = $this->openCircuit();
        $this->assertNull($this->key($connection)['adaptiveCap'], 'failures that are neither rate-limited nor slow');
        $probe = $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 429, 'retryAfter' => '30']), 1);
        $this->backoffRunsOut($connection);

        $this->drain();

        $this->assertCount(6, $this->deliveries($connection), 'the probe called');
        $this->assertSame('dead', $this->job($probe)['status']);
        $this->assertNull($this->key($connection)['adaptiveCap']);
    }

    /**
     * Links (D-014): a successful create links the step's record to the remote record its output names, in the job's
     * transaction, and the step goes on by done with the output.
     */
    public function testASuccessfulCreateLinksTheRecord()
    {
        $connection = $this->connection();
        $subject = new LinkSubject('Issue', create_guid());
        $this->enqueue(new ExecuteRequest($connection, 'create_record', ['title' => 'a'], 'key-1', 'step-1', $subject));

        $this->drain();

        $link = $this->link($connection, $subject);
        $this->assertSame(
            ['remoteType' => FakeConnector::RECORD, 'remoteId' => 'rec-a', 'remoteKey' => 'REC-a', 'remoteUrl' => 'https://fake.example/records/REC-a'],
            array_intersect_key($link, array_flip(['remoteType', 'remoteId', 'remoteKey', 'remoteUrl']))
        );
        $this->assertSame($this->row($connection)['workspaceId'], $link['workspaceId']);
        $this->assertSame(ExecuteResult::SUCCEEDED, $this->resumer->calls[0][1]);
    }

    /**
     * A create for a record already linked makes no call: the step goes on by already_linked with the link's remote id,
     * key and URL, and no delivery is written.
     */
    public function testARetriedCreateFindsTheLinkAndMakesNoCall()
    {
        $connection = $this->connection();
        $subject = new LinkSubject('Issue', create_guid());
        $this->enqueue(new ExecuteRequest($connection, 'create_record', ['title' => 'a'], 'step-1', 'step-1', $subject));
        $this->drain();
        $second = $this->enqueue(new ExecuteRequest($connection, 'create_record', ['title' => 'b'], 'step-2', 'step-2', $subject));

        $this->drain();

        $this->assertSame('succeeded', $this->job($second)['status']);
        $this->assertCount(1, $this->deliveries($connection), 'the second create made no call');
        $this->assertSame(
            ['step-2', ExecuteResult::BUSINESS_OUTCOME, ['remoteId' => 'rec-a', 'remoteKey' => 'REC-a', 'remoteUrl' => 'https://fake.example/records/REC-a'], null, true],
            $this->resumer->calls[1]
        );
        $this->assertSame('rec-a', $this->link($connection, $subject)['remoteId']);
    }

    /**
     * Acceptance: create then update of the same Gaia record reach the same remote id without the flow passing it.
     */
    public function testAnUpdateAfterACreateReachesTheSameRemoteRecord()
    {
        $connection = $this->connection();
        $subject = new LinkSubject('Issue', create_guid());
        $this->enqueue(new ExecuteRequest($connection, 'create_record', ['title' => 'a'], null, 'step-1', $subject));
        $this->drain();
        $this->enqueue(new ExecuteRequest($connection, 'update_record', ['title' => 'renamed'], null, 'step-2', $subject));

        $this->drain();

        $this->assertSame(['step-2', ExecuteResult::SUCCEEDED, ['remoteId' => 'rec-a'], null, true], $this->resumer->calls[1]);
        $this->assertCount(2, $this->deliveries($connection));
    }

    /**
     * A remoteId in a targets call's input wins over the link, and needs no subject.
     */
    public function testATargetsCallKeepsTheRemoteIdItIsGiven()
    {
        $connection = $this->connection();
        $this->enqueue(new ExecuteRequest($connection, 'update_record', ['remoteId' => 'rec-given'], null, 'step-1'));

        $this->drain();

        $this->assertSame(['step-1', ExecuteResult::SUCCEEDED, ['remoteId' => 'rec-given'], null, true], $this->resumer->calls[0]);
    }

    /**
     * A blank remoteId is no remoteId: the link names the target. The subject is trimmed, so a stray space finds it.
     */
    public function testABlankRemoteIdTakesTheLinkOfATrimmedSubject()
    {
        $connection = $this->connection();
        $id = create_guid();
        $this->enqueue(new ExecuteRequest($connection, 'create_record', ['title' => 'a'], null, 'step-1', new LinkSubject('Issue', $id)));
        $this->drain();
        $this->enqueue(new ExecuteRequest($connection, 'update_record', ['remoteId' => '  '], null, 'step-2', new LinkSubject(' Issue', $id . ' ')));

        $this->drain();

        $this->assertSame(['step-2', ExecuteResult::SUCCEEDED, ['remoteId' => 'rec-a'], null, true], $this->resumer->calls[1]);
    }

    /**
     * A targets call with no remoteId and no link fails non-retryable without a call, unless the operation declares
     * not_linked, which the step goes on by.
     */
    public function testATargetsCallWithoutALinkFailsOrEndsNotLinked()
    {
        $connection = $this->connection();
        $subject = new LinkSubject('Issue', create_guid());
        $update = $this->enqueue(new ExecuteRequest($connection, 'update_record', ['title' => 'x'], null, 'step-1', $subject));
        $this->enqueue(new ExecuteRequest($connection, 'comment_record', ['title' => 'x'], null, 'step-2', $subject));
        $unnamed = $this->enqueue(new ExecuteRequest($connection, 'update_record', ['title' => 'x'], null, 'step-3'));

        $this->drain();

        $this->assertSame('dead', $this->job($update)['status']);
        $this->assertStringContainsString("Issue {$subject->localId()} is not linked to a fake.record", $this->job($update)['lastError']);
        $this->assertStringContainsString('the step names no Gaia record', $this->job($unnamed)['lastError']);
        $byStep = [];
        foreach ($this->resumer->calls as $call) {
            $byStep[$call[0]] = $call;
        }
        $this->assertSame([ExecuteResult::FAILED, 'non_retryable'], [$byStep['step-1'][1], $byStep['step-1'][3]]);
        $this->assertSame(['step-2', ExecuteResult::BUSINESS_OUTCOME, [], null, true], $byStep['step-2']);
        $this->assertSame([], $this->deliveries($connection), 'no call was made');
    }

    /**
     * No link is written when the create fails, when its attempt rolls back, when it returns no remote id (a
     * non-retryable failure after the call) or when the call names no record.
     */
    public function testNoLinkWithoutASuccessfulCommittedCreateForARecord()
    {
        $connection = $this->connection();
        $failed = new LinkSubject('Issue', create_guid());
        $rolledBack = new LinkSubject('Issue', create_guid());
        $noId = new LinkSubject('Issue', create_guid());
        $this->enqueue(new ExecuteRequest($connection, 'create_record', ['title' => 'a', 'status' => 500], null, 'step-1', $failed), 1);
        $this->enqueue(new ExecuteRequest($connection, 'create_record', ['title' => 'b', 'noRemoteId' => true], null, 'step-2', $noId));
        $this->enqueue(new ExecuteRequest($connection, 'create_record', ['title' => 'c'], null, 'step-3'));
        $this->drain();
        $this->resumer->failSucceeded = true;
        $this->enqueue(new ExecuteRequest($connection, 'create_record', ['title' => 'd'], null, 'step-4', $rolledBack), 1);

        $this->drain();

        $this->assertNull($this->link($connection, $failed));
        $this->assertNull($this->link($connection, $rolledBack));
        $this->assertNull($this->link($connection, $noId));
        $this->assertSame(0, (int) $this->app->fetchColumn('SELECT count(*) FROM integration_links WHERE "connectionId" = ?', [$connection]));
        $noIdDelivery = array_values(array_filter($this->deliveries($connection), function ($delivery) {
            return $delivery['stepId'] === 'step-2';
        }));
        $this->assertSame(['failed', 'non_retryable'], [$noIdDelivery[0]['outcome'], $noIdDelivery[0]['errorClass']]);
        $this->assertStringContainsString('returned no usable remoteId', (string) $noIdDelivery[0]['error']);
    }

    /**
     * A payload whose link is not an entityType and localId is refused, without a call.
     */
    public function testAMalformedLinkSubjectIsRefused()
    {
        $connection = $this->connection();
        $queue = new PostgresJobQueue($this->app, $this->config());
        $this->app->begin();
        $row = $queue->enqueue(new NewJob($this->lane, IntegrationExecuteJob::KIND, [
            'connectionId' => $connection,
            'operation' => 'create_record',
            'input' => ['title' => 'a'],
            'link' => ['entityType' => 'Issue'],
        ], ['maxAttempts' => 3]));
        $this->app->commit();

        $this->drain();

        $this->assertSame('dead', $this->job((string) $row['id'])['status']);
        $this->assertStringContainsString('needs an entityType and a localId', $this->job((string) $row['id'])['lastError']);
        $this->assertSame([], $this->deliveries($connection));
    }

    /**
     * @param string $connection
     * @param LinkSubject $subject
     * @return array|null The subject's fake.record link through the connection
     */
    private function link(string $connection, LinkSubject $subject): ?array
    {
        $row = $this->app->fetchOne(
            'SELECT * FROM integration_links WHERE "connectionId" = ? AND "entityType" = ? AND "localId" = ?',
            Enum::FETCH_ASSOC,
            [$connection, $subject->entityType(), $subject->localId()]
        );

        return $row ?: null;
    }

    /**
     * A connection whose circuit five failed calls opened.
     *
     * @return string
     */
    private function openCircuit(): string
    {
        $connection = $this->connection();
        for ($i = 0; $i < 5; $i++) {
            $this->enqueue(new ExecuteRequest($connection, 'get_item', ['id' => 'x', 'status' => 503]), 1);
        }
        $this->drain();

        return $connection;
    }

    /**
     * Move the circuit's retry time and its key's hold into the past, as when the backoff ran out.
     *
     * @param string $connection
     * @return void
     */
    private function backoffRunsOut(string $connection): void
    {
        $past = '(now() AT TIME ZONE \'UTC\') - interval \'1 second\'';
        $this->app->execute('UPDATE integration_connections SET "circuitRetryAt" = ' . $past . ' WHERE id = ?', [$connection]);
        $this->app->execute('UPDATE runtime_keys SET "heldUntil" = ' . $past . ' WHERE "key" = ?', [IntegrationExecuteJob::concurrencyKey($connection)]);
    }

    /**
     * @param string $connection
     * @return array|false The runtime_keys row of the connection's key
     */
    private function key(string $connection)
    {
        return $this->app->fetchOne(
            'SELECT * FROM runtime_keys WHERE "key" = ?',
            Enum::FETCH_ASSOC,
            [IntegrationExecuteJob::concurrencyKey($connection)]
        );
    }

    private function holds(): ConnectionKeyHolds
    {
        return new ConnectionKeyHolds($this->app, new PostgresJobQueue($this->app, $this->config()));
    }

    private function connection(array $values = []): string
    {
        $id = create_guid();
        $this->connections[] = $id;
        $this->app->execute(
            'INSERT INTO integration_connections (id, "workspaceId", "connectorKey", "connectorVersion", name, credentials,'
            . ' config, status, "failureStreak", deleted, "createdUser", "createdUserName", "modifiedUser",'
            . ' "modifiedUserName", "dateCreated", "dateModified") VALUES (?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS int), false,'
            . ' \'1\', \'Admin\', \'1\', \'Admin\', now(), now())',
            [
                $id,
                create_guid(),
                FakeConnector::KEY,
                FakeConnector::VERSION,
                'Fake ' . $id,
                json_encode(['token' => $this->cipher->encrypt(FakeConnector::VALID_TOKEN)]),
                json_encode(($values['config'] ?? []) + ['baseUrl' => 'https://fake.example.com']),
                $values['status'] ?? 'active',
                $values['failureStreak'] ?? 0,
            ]
        );

        return $id;
    }

    private function enqueue(ExecuteRequest $request, int $maxAttempts = 5): string
    {
        $new = IntegrationExecuteJob::newJob($request, ['maxAttempts' => $maxAttempts]);
        $queue = new PostgresJobQueue($this->app, $this->config());
        $this->app->begin();
        $row = $queue->enqueue(new NewJob($this->lane, $new->kind(), json_decode($new->payload(), true), [
            'maxAttempts' => $maxAttempts,
            'concurrencyKey' => $new->concurrencyKey(),
        ]));
        $this->app->commit();

        return (string) $row['id'];
    }

    private function drain(bool $withResumer = true, string $connector = FakeConnector::class): void
    {
        $config = $this->config();
        $execution = new IntegrationExecution(
            $this->work,
            new ConnectorRegistry([FakeConnector::KEY => [FakeConnector::VERSION => $connector]]),
            $withResumer ? $this->resumer : null,
            new ConnectionCredentials($this->cipher),
            null,
            null,
            $this->log
        );
        $worker = new Worker(
            new PostgresJobQueue($this->control, $config),
            new PostgresJobQueue($this->work, $config),
            $this->work,
            new JobNotifications($this->control),
            new JobHandlers([new IntegrationExecuteHandler($execution)]),
            $config,
            new WorkerSignals(25),
            new LeaseReaper($this->control, $config, new JobFailurePolicy($config, function () {
                return 0;
            })),
            new Logger('test', ['local' => new StreamAdapter('php://memory')]),
            'test-worker'
        );
        $worker->drain([$this->lane]);
    }

    private function config(): RuntimeConfig
    {
        // A one-day backoff base and ceiling: with full jitter the retry is due within a day, past a minute but for a
        // vanishing chance.
        return new RuntimeConfig([
            'lanes' => [$this->lane, 'interactive'],
            'reservedLanes' => ['interactive'],
            'retry' => ['baseSeconds' => $this->retryBaseSeconds, 'maxBackoffSeconds' => max(86400, $this->retryBaseSeconds)],
        ]);
    }

    private function job(string $id): array
    {
        return $this->app->fetchOne('SELECT * FROM jobs WHERE id = ?', Enum::FETCH_ASSOC, [$id]);
    }

    private function row(string $connection): array
    {
        return $this->app->fetchOne('SELECT * FROM integration_connections WHERE id = ?', Enum::FETCH_ASSOC, [$connection]);
    }

    private function millitokens(string $key): ?int
    {
        $row = $this->app->fetchOne('SELECT millitokens FROM integration_rate_buckets WHERE "key" = ?', Enum::FETCH_ASSOC, [$key]);

        return $row ? (int) $row['millitokens'] : null;
    }

    private function deliveries(string $connection): array
    {
        return $this->app->fetchAll(
            'SELECT * FROM integration_deliveries WHERE "connectionId" = ? ORDER BY attempt, "createdAt"',
            Enum::FETCH_ASSOC,
            [$connection]
        );
    }
}

