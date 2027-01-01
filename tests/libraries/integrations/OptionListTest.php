<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\FieldOption;
use Gaia\Libraries\Integrations\Jobs\OptionListJob;
use Gaia\Libraries\Integrations\Jobs\OptionListCleanup;
use Gaia\Libraries\Integrations\OptionListRequest;
use Gaia\Libraries\Runtime\Handlers\OptionListCleanupHandler;
use Gaia\Libraries\Runtime\Handlers\OptionListHandler;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobFailure;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RateLimitedJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests the option list request check, the `integration.options` job and the cleanup (Integrations D-026).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OptionListTest extends TestCase
{
    /**
     * @var array[] The statements the fake connection ran: [sql, bind]
     */
    private $executed = [];

    /**
     * @var bool Whether the fake connection throws when the job stores `done`
     */
    private $storeFails = false;

    private function registry(): ConnectorRegistry
    {
        return new ConnectorRegistry([OptionsFakeConnector::KEY => ['1' => OptionsFakeConnector::class]]);
    }

    public function testARequestForAMarkedFieldWithItsContextIsValid()
    {
        $request = new OptionListRequest($this->registry());

        $this->assertNull($request->problem('fake-options', '1', 'file_item', 'type', ['project' => 'p-1']));
        $this->assertNull($request->problem('fake-options', '1', 'file_item', 'project', []));
    }

    public function testARequestMayLeaveOutTheFieldsTheChoicesDependOn()
    {
        $this->assertNull((new OptionListRequest($this->registry()))->problem('fake-options', '1', 'file_item', 'type', []));
    }

    /**
     * @dataProvider refusals
     */
    public function testEachRefusalNamesItsProblem($operation, $field, $context, $fragment)
    {
        $problem = (new OptionListRequest($this->registry()))->problem('fake-options', '1', $operation, $field, $context);

        $this->assertStringContainsString($fragment, (string) $problem);
    }

    public static function refusals(): array
    {
        return [
            'unknown operation' => ['nope', 'type', [], 'does not declare the operation'],
            'field without x-options' => ['file_item', 'name', [], 'does not list choices'],
            'context outside dependsOn' => ['file_item', 'project', ['type' => 'x'], 'do not depend on: type'],
            'context not an object' => ['file_item', 'type', ['p-1'], 'must be an object'],
            'context a scalar' => ['file_item', 'type', 'x', 'must be an object'],
        ];
    }

    public function testTheJobIsQueuedOnTheExternalLaneOncePerListAndPerConnection()
    {
        $queued = [];
        $jobs = $this->createMock(JobQueue::class);
        $jobs->method('enqueue')->willReturnCallback(function (NewJob $job) use (&$queued) {
            $queued[] = $job;

            return [];
        });

        (new OptionListJob($this->db(null, null), $jobs))->queue('l1', 'c1');

        $this->assertSame('external', $queued[0]->lane());
        $this->assertSame('integration.options', $queued[0]->kind());
        $this->assertSame('integration.options:l1', $queued[0]->idempotencyKey());
        $this->assertSame('options:c1', $queued[0]->concurrencyKey());
        $this->assertSame(2, $queued[0]->maxAttempts());
        $this->assertSame(
            ['listId' => 'l1', 'retry' => ['baseSeconds' => 1, 'maxBackoffSeconds' => 1]],
            json_decode($queued[0]->payload(), true)
        );
    }

    public function testTheJobStoresTheOptionsAsDone()
    {
        $this->assertTrue($this->runList(new OptionsFakeConnector()));

        $update = $this->update();
        $this->assertSame('done', $update[1][0]);
        $this->assertSame([['value' => 'type-1', 'label' => 'Type one']], json_decode($update[1][1], true));
        $this->assertSame('false', $update[1][2]);
    }

    public function testMoreThanTheCapIsCutAndSaidSo()
    {
        $connector = new class extends OptionsFakeConnector {
            public function fieldOptions($connection, string $operation, string $field, array $context): array
            {
                $options = [];
                for ($i = 0; $i < OptionListJob::MAX_OPTIONS + 5; $i++) {
                    $options[] = new FieldOption("v$i", "Label $i");
                }

                return $options;
            }
        };
        $this->runList($connector);

        $update = $this->update();
        $this->assertCount(OptionListJob::MAX_OPTIONS, json_decode($update[1][1], true));
        $this->assertSame('true', $update[1][2]);
    }

    public function testAConnectionThatIsNotActiveFailsTheRowWithoutCallingTheRemote()
    {
        $connector = new class extends OptionsFakeConnector {
            public $called = false;

            public function fieldOptions($connection, string $operation, string $field, array $context): array
            {
                $this->called = true;

                return [];
            }
        };
        $this->runList($connector, 'paused');

        $update = $this->update();
        $this->assertSame('failed', $update[1][0]);
        $this->assertStringContainsString('paused', $update[1][1]);
        $this->assertFalse($connector->called);
    }

    public function testAConnectorErrorStoresItsClassAndMessageWithoutTheSecret()
    {
        $connector = new class extends OptionsFakeConnector {
            public function fieldOptions($connection, string $operation, string $field, array $context): array
            {
                throw ConnectorError::nonRetryable('Refused the token secret-token-1');
            }
        };
        $this->runList($connector);

        $update = $this->update();
        $this->assertSame('failed', $update[1][0]);
        $this->assertStringStartsWith('non_retryable: Refused the token ***', $update[1][1]);
    }

    public function testAConnectorExceptionFailsTheRowOnTheFirstAttempt()
    {
        $connector = new class extends OptionsFakeConnector {
            public function fieldOptions($connection, string $operation, string $field, array $context): array
            {
                throw new \RuntimeException('Broke with secret-token-1');
            }
        };
        $this->runList($connector);

        $update = $this->update();
        $this->assertSame('failed', $update[1][0]);
        $this->assertStringContainsString('The connector failed unexpectedly: Broke with ***', $update[1][1]);
    }

    public function testARetryableErrorIsRetriedOnceThenStoredAsFailed()
    {
        $connector = new class extends OptionsFakeConnector {
            public function fieldOptions($connection, string $operation, string $field, array $context): array
            {
                throw ConnectorError::retryable('Remote busy');
            }
        };
        try {
            $this->runList($connector);
            $this->fail('The first retryable error should propagate.');
        } catch (RetryableJobError $retry) {
            $this->assertNull($this->update());
        }

        $this->runList($connector, 'active', true);
        $update = $this->update();
        $this->assertSame('failed', $update[1][0]);
        $this->assertSame('retryable: Remote busy', $update[1][1]);
    }

    public function testARetryableErrorWithAShortRetrySucceedsOnTheSecondAttempt()
    {
        $connector = new class extends OptionsFakeConnector {
            public static $calls = 0;

            public function fieldOptions($connection, string $operation, string $field, array $context): array
            {
                if (++self::$calls === 1) {
                    throw ConnectorError::rateLimited('Too many calls', '2');
                }

                return parent::fieldOptions($connection, $operation, $field, $context);
            }
        };
        try {
            $this->runList($connector);
            $this->fail('A Retry-After of 2 s should be retried.');
        } catch (RateLimitedJobError $retry) {
            $this->assertSame('2', $retry->retryAfter());
            $this->assertNull($this->update());
        }

        $this->assertTrue($this->runList($connector, 'active', true));
        $this->assertSame('done', $this->update()[1][0]);
        $this->assertSame(2, $connector::$calls);
    }

    public function testALongRetryAfterFailsTheRowAtOnce()
    {
        $connector = new class extends OptionsFakeConnector {
            public function fieldOptions($connection, string $operation, string $field, array $context): array
            {
                throw ConnectorError::rateLimited('Too many calls', '60');
            }
        };
        $this->runList($connector);

        $update = $this->update();
        $this->assertSame('failed', $update[1][0]);
        $this->assertSame('rate_limited: Too many calls (Retry-After: 60)', $update[1][1]);
    }

    public function testARetryThatCannotStartSoonAfterTheRequestFailsTheRowAtOnce()
    {
        $connector = new class extends OptionsFakeConnector {
            public function fieldOptions($connection, string $operation, string $field, array $context): array
            {
                throw ConnectorError::retryable('Jira could not be reached: timed out');
            }
        };
        $this->runList($connector, 'active', false, gmdate('Y-m-d H:i:s', time() - 11));

        $update = $this->update();
        $this->assertSame('failed', $update[1][0]);
        $this->assertSame('retryable: Jira could not be reached: timed out', $update[1][1]);
    }

    public function testAnUnreadableCreationDateCountsAsNow()
    {
        $connector = new class extends OptionsFakeConnector {
            public function fieldOptions($connection, string $operation, string $field, array $context): array
            {
                throw ConnectorError::retryable('Remote busy');
            }
        };
        $this->expectException(RetryableJobError::class);
        $this->runList($connector, 'active', false, 'not a date');
    }

    public function testARetryAfterOfOneMoreThanTheWindowFailsTheRowAtOnce()
    {
        $connector = new class extends OptionsFakeConnector {
            public function fieldOptions($connection, string $operation, string $field, array $context): array
            {
                throw ConnectorError::rateLimited('Too many calls', '3');
            }
        };
        $this->runList($connector, 'active', false, gmdate('Y-m-d H:i:s', time() - 3));

        $this->assertSame('failed', $this->update()[1][0]);
    }

    public function testTheHandlerTellsTheJobWhetherAnEarlierTryFailed()
    {
        $this->assertFalse((new Job(['attempts' => 1, 'maxAttempts' => 2]))->failedBefore());
        $this->assertTrue((new Job(['attempts' => 2, 'maxAttempts' => 2]))->failedBefore());
        $this->assertTrue((new Job(['attempts' => 1, 'maxAttempts' => 2, 'lastError' => 'Too many calls']))->failedBefore());
    }

    public function testARowNoLongerPendingIsLeftAlone()
    {
        $job = new OptionListJob($this->db(['id' => 'l1', 'connectionId' => 'c1', 'status' => 'done'], null), $this->createMock(JobQueue::class), $this->registry());

        $this->assertFalse($job->run(['listId' => 'l1']));
        $this->assertNull($this->update());
    }

    public function testAPayloadWithoutAListIdIsNotRetried()
    {
        $this->expectException(NonRetryableJobError::class);
        (new OptionListJob($this->db(null, null), $this->createMock(JobQueue::class)))->run([]);
    }

    public function testAFailureStoringTheResultFailsTheRowOnceTheJobIsDead()
    {
        $this->storeFails = true;
        $context = $this->context();
        try {
            $this->runList(new OptionsFakeConnector(), 'active', true, null, $context);
            $this->fail('The store failure should end the attempt.');
        } catch (\RuntimeException $stored) {
            $this->assertStringContainsString('secret-token-1', $stored->getMessage());
        }
        $this->executed = [];

        $this->failAttempt($context, JobFailure::DEAD, $stored->getMessage());

        $update = $this->update();
        $this->assertNotNull($update, 'A dead job fails its row.');
        $this->assertStringContainsString('status = ?', $update[0]);
        $this->assertStringContainsString('WHERE id = ? AND status = ?', $update[0]);
        $this->assertSame('failed', $update[1][0]);
        $this->assertSame('The list job failed: retryable: could not store for ***', $update[1][1]);
        $this->assertSame(['l1', 'pending'], array_slice($update[1], -2));
    }

    public function testAnAttemptThatWillBeRetriedLeavesTheRowPending()
    {
        $this->storeFails = true;
        $context = $this->context();
        try {
            $this->runList(new OptionsFakeConnector(), 'active', false, null, $context);
        } catch (\RuntimeException $stored) {
        }
        $this->executed = [];

        $this->failAttempt($context, JobFailure::QUEUED, 'could not store');

        $this->assertNull($this->update());
    }

    public function testAJobThatDiesBeforeReadingTheRowStillFailsIt()
    {
        $context = $this->context();
        $this->executed = [];
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchOne')->willThrowException(new \RuntimeException('server closed the connection'));
        $db->method('execute')->willReturnCallback(function ($sql, $bind = []) {
            $this->executed[] = [$sql, $bind];

            return true;
        });
        $job = new OptionListJob($db, $this->createMock(JobQueue::class), $this->registry());
        try {
            $job->run(['listId' => 'l1'], true, $context);
        } catch (\RuntimeException $lost) {
        }

        $this->failAttempt($context, JobFailure::DEAD, 'server closed the connection');

        $this->assertSame('The list job failed: retryable: server closed the connection', $this->update()[1][1]);
    }

    public function testTheHandlerHandsTheJobItsContext()
    {
        $this->storeFails = true;
        $context = $this->context();
        $handler = new OptionListHandler($this->optionListJob(new OptionsFakeConnector()));
        try {
            $handler->handle(new Job(['payload' => json_encode(['listId' => 'l1']), 'attempts' => 2, 'maxAttempts' => 2]), $context);
        } catch (\RuntimeException $stored) {
        }

        $this->assertCount(1, $context->failureCallbacks());
    }

    public function testTheCleanupDeletesRowsOlderThanADay()
    {
        $db = $this->db(null, null);
        $db->method('affectedRows')->willReturn(3);

        $removed = (new OptionListCleanup($db))->run(new \DateTimeImmutable('2026-12-29 10:00:00', new \DateTimeZone('UTC')));

        $this->assertSame(3, $removed);
        $this->assertStringContainsString('DELETE FROM integration_option_lists', $this->executed[0][0]);
        $this->assertSame(['2026-12-28 10:00:00'], $this->executed[0][1]);
    }

    public function testTheHandlersAndTheScheduleAreRegistered()
    {
        $this->assertSame('integration.options', (new OptionListHandler())->kind());
        $this->assertSame('integrationoptionlist.cleanup', (new OptionListCleanupHandler())->kind());
        $schedules = require dirname(__DIR__, 3) . '/app/metadata/systemschedules.php';
        $this->assertSame('integrationoptionlist.cleanup', $schedules['integrationoptionlist.cleanup']['jobKind']);
        $this->assertSame('bulk', $schedules['integrationoptionlist.cleanup']['lane']);
    }

    private function runList($connector, string $status = 'active', bool $retried = false, ?string $created = null, ?JobContext $context = null): bool
    {
        return $this->optionListJob($connector, $status, $created)->run(['listId' => 'l1'], $retried, $context);
    }

    private function optionListJob($connector, string $status = 'active', ?string $created = null): OptionListJob
    {
        $this->executed = [];
        $cipher = new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $connection = [
            'id' => 'c1',
            'connectorKey' => 'fake-options',
            'connectorVersion' => '1',
            'config' => json_encode(['baseUrl' => 'https://fake.example.com']),
            'credentials' => json_encode(['token' => $cipher->encrypt('secret-token-1')]),
            'status' => $status,
        ];
        return new OptionListJob(
            $this->db(['id' => 'l1', 'connectionId' => 'c1', 'operation' => 'file_item', 'field' => 'type', 'context' => '{"project":"p-1"}', 'status' => 'pending', 'dateCreated' => $created ?? gmdate('Y-m-d H:i:s')], $connection),
            $this->createMock(JobQueue::class),
            new ConnectorRegistry([OptionsFakeConnector::KEY => ['1' => get_class($connector)]]),
            $cipher
        );
    }

    private function context(): JobContext
    {
        return new JobContext($this->createMock(JobQueue::class), 'j1', 'worker-1');
    }

    private function failAttempt(JobContext $context, string $status, string $error): void
    {
        $failure = new JobFailure($status, null, true, 'retryable', $error);
        foreach ($context->failureCallbacks() as $callback) {
            $callback($failure);
        }
    }

    /**
     * @return array|null The UPDATE of the option list: [sql, bind]
     */
    private function update()
    {
        foreach ($this->executed as $statement) {
            if (strpos($statement[0], 'UPDATE integration_option_lists ') === 0) {
                return $statement;
            }
        }

        return null;
    }

    private function db($list, $connection)
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchOne')->willReturnCallback(function ($sql) use ($list, $connection) {
            return (strpos($sql, 'integration_option_lists') !== false ? $list : $connection) ?? [];
        });
        $db->method('execute')->willReturnCallback(function ($sql, $bind = []) {
            if ($this->storeFails && ($bind[0] ?? null) === 'done') {
                throw new \RuntimeException('could not store for secret-token-1');
            }
            $this->executed[] = [$sql, $bind];

            return true;
        });

        return $db;
    }
}
