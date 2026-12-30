<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorCatalog;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorNotFound;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\CustomField;
use Gaia\Libraries\Integrations\FieldListRequest;
use Gaia\Libraries\Integrations\Jobs\FieldListCleanup;
use Gaia\Libraries\Integrations\Jobs\FieldListJob;
use Gaia\Libraries\Runtime\Handlers\FieldListCleanupHandler;
use Gaia\Libraries\Runtime\Handlers\FieldListHandler;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobFailure;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests the custom field value, the field list request check, the `integration.fields` job and the cleanup
 * (Integrations D-029). The retry rules the job shares with the option list are covered by OptionListTest.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FieldListTest extends TestCase
{
    /**
     * @var array[] The statements the fake connection ran: [sql, bind]
     */
    private $executed = [];

    private function registry(): ConnectorRegistry
    {
        return new ConnectorRegistry([
            CustomFieldsFakeConnector::KEY => ['1' => CustomFieldsFakeConnector::class],
            FakeConnector::KEY => ['1' => FakeConnector::class],
        ]);
    }

    public function testACustomFieldKeepsItsPathTitleAndType()
    {
        $field = new CustomField('issue.fields.customfield_10042.value', 'Application', 'string');

        $this->assertSame(
            ['path' => 'issue.fields.customfield_10042.value', 'title' => 'Application', 'type' => 'string'],
            $field->toArray()
        );
        $this->assertSame('any', (new CustomField('a', 'A'))->type());
    }

    /**
     * @dataProvider badFields
     */
    public function testABadCustomFieldIsRefused($path, $title, $type)
    {
        $this->expectException(\InvalidArgumentException::class);
        new CustomField($path, $title, $type);
    }

    public static function badFields(): array
    {
        return [
            'empty path' => ['', 'T', 'string'],
            'path with a space' => ['issue.my field', 'T', 'string'],
            'path with an empty name' => ['issue..x', 'T', 'string'],
            'empty title' => ['a', ' ', 'string'],
            'unknown type' => ['a', 'T', 'date'],
        ];
    }

    public function testARequestForADeclaredTriggerOfAListingConnectorIsValid()
    {
        $this->assertNull((new FieldListRequest($this->registry()))->problem('fake-fields', '1', 'item.created'));
    }

    public function testAConnectorWithoutTheCapabilityIsRefused()
    {
        $problem = (new FieldListRequest($this->registry()))->problem('fake', '1', 'item.created');

        $this->assertStringContainsString('does not list custom fields', (string) $problem);
    }

    public function testAnUndeclaredEventTypeIsRefused()
    {
        $problem = (new FieldListRequest($this->registry()))->problem('fake-fields', '1', 'item.exploded');

        $this->assertStringContainsString('no trigger for the event type item.exploded', (string) $problem);
    }

    public function testAnUnregisteredConnectorThrows()
    {
        $this->expectException(ConnectorNotFound::class);
        (new FieldListRequest($this->registry()))->problem('nope', '1', 'item.created');
    }

    public function testTheCatalogSaysWhichConnectorsListCustomFields()
    {
        $entries = (new ConnectorCatalog($this->registry()))->all();

        $this->assertSame(['fake-fields' => true, 'fake' => false], array_column($entries, 'customFields', 'key'));
    }

    public function testTheJobIsQueuedOnTheExternalLaneOncePerListAndPerConnection()
    {
        $queued = [];
        $jobs = $this->createMock(JobQueue::class);
        $jobs->method('enqueue')->willReturnCallback(function (NewJob $job) use (&$queued) {
            $queued[] = $job;

            return [];
        });

        (new FieldListJob($this->db(null, null), $jobs))->queue('l1', 'c1');

        $this->assertSame('external', $queued[0]->lane());
        $this->assertSame('integration.fields', $queued[0]->kind());
        $this->assertSame('integration.fields:l1', $queued[0]->idempotencyKey());
        $this->assertSame('fields:c1', $queued[0]->concurrencyKey());
        $this->assertSame(2, $queued[0]->maxAttempts());
        $this->assertSame(
            ['listId' => 'l1', 'retry' => ['baseSeconds' => 1, 'maxBackoffSeconds' => 1]],
            json_decode($queued[0]->payload(), true)
        );
    }

    public function testTheFieldsCapHasItsOwnConcurrencyCap()
    {
        $config = [];
        require dirname(__DIR__, 3) . '/config/runtime.php';

        $this->assertSame(2, $config['runtime']['concurrencyCaps']['fields:']);
    }

    public function testTheJobStoresTheFieldsAsDone()
    {
        $this->assertTrue($this->runList(new CustomFieldsFakeConnector()));

        $update = $this->update();
        $this->assertStringContainsString('"fields" = ?', $update[0]);
        $this->assertSame('done', $update[1][0]);
        $this->assertSame(
            [['path' => 'fields.customfield_1.value', 'title' => 'Application (item.created)', 'type' => 'string']],
            json_decode($update[1][1], true)
        );
        $this->assertSame('false', $update[1][2]);
    }

    public function testMoreThanTheCapIsCutAndSaidSoAndARepeatedPathIsKeptOnce()
    {
        $connector = new class extends CustomFieldsFakeConnector {
            public function customFields($connection, string $eventType): array
            {
                $fields = [new CustomField('f0', 'Repeated')];
                for ($i = 0; $i < FieldListJob::MAX_FIELDS + 5; $i++) {
                    $fields[] = new CustomField("f$i", "Field $i");
                }

                return $fields;
            }
        };
        $this->runList($connector);

        $stored = json_decode($this->update()[1][1], true);
        $this->assertCount(FieldListJob::MAX_FIELDS, $stored);
        $this->assertSame('Repeated', $stored[0]['title']);
        $this->assertSame('true', $this->update()[1][2]);
    }

    public function testAConnectorThatThrowsFailsTheRowWithItsMessageOnTheFirstAttempt()
    {
        $connector = new class extends CustomFieldsFakeConnector {
            public function customFields($connection, string $eventType): array
            {
                throw new \RuntimeException('Fields endpoint exploded for secret-token-1');
            }
        };

        $this->assertTrue($this->runList($connector));
        $this->assertSame('failed', $this->update()[1][0]);
        $this->assertSame('The connector failed unexpectedly: Fields endpoint exploded for ***', $this->update()[1][1]);
    }

    public function testAConnectorErrorStoresItsClassAndMessage()
    {
        $connector = new class extends CustomFieldsFakeConnector {
            public function customFields($connection, string $eventType): array
            {
                throw ConnectorError::needsAttention('Token refused');
            }
        };

        $this->runList($connector);
        $this->assertSame('failed', $this->update()[1][0]);
        $this->assertSame('needs_attention: Token refused', $this->update()[1][1]);
    }

    public function testARetryableErrorIsRetriedOnceThenStoredAsFailed()
    {
        $connector = new class extends CustomFieldsFakeConnector {
            public function customFields($connection, string $eventType): array
            {
                throw ConnectorError::retryable('Remote busy');
            }
        };

        try {
            $this->runList($connector);
            $this->fail('The first attempt should propagate the retryable error.');
        } catch (RetryableJobError $retry) {
            $this->assertNull($this->update());
        }
        $this->assertTrue($this->runList($connector, 'active', true));
        $this->assertSame('failed', $this->update()[1][0]);
        $this->assertSame('retryable: Remote busy', $this->update()[1][1]);
    }

    public function testAConnectorThatLostTheCapabilityFailsTheRow()
    {
        $this->assertTrue($this->runList(new FakeConnector(), 'active', false, FakeConnector::KEY));

        $this->assertSame('failed', $this->update()[1][0]);
        $this->assertSame('The connector of this connection does not list custom fields.', $this->update()[1][1]);
    }

    public function testAConnectionThatIsNotActiveFailsTheRowWithoutCallingTheRemote()
    {
        $connector = new class extends CustomFieldsFakeConnector {
            public function customFields($connection, string $eventType): array
            {
                throw new \LogicException('The remote must not be called.');
            }
        };

        $this->runList($connector, 'disabled');
        $this->assertSame('failed', $this->update()[1][0]);
        $this->assertStringContainsString('not active', $this->update()[1][1]);
    }

    public function testARowNoLongerPendingIsLeftAlone()
    {
        $job = new FieldListJob($this->db(['id' => 'l1', 'connectionId' => 'c1', 'status' => 'done'], null), $this->createMock(JobQueue::class), $this->registry());

        $this->assertFalse($job->run(['listId' => 'l1']));
        $this->assertNull($this->update());
    }

    public function testAPayloadWithoutAListIdIsNotRetried()
    {
        $this->expectException(NonRetryableJobError::class);
        (new FieldListJob($this->db(null, null), $this->createMock(JobQueue::class)))->run([]);
    }

    public function testWhenStoringTheFieldsThrowsTheDeadJobFailsTheRow()
    {
        $this->executed = [];
        $db = $this->db(['id' => 'l1', 'connectionId' => 'c1', 'eventType' => 'item.created', 'status' => 'pending', 'dateCreated' => gmdate('Y-m-d H:i:s')], [
            'id' => 'c1', 'connectorKey' => CustomFieldsFakeConnector::KEY, 'connectorVersion' => '1', 'config' => '{}', 'credentials' => null, 'status' => 'active',
        ], true);
        $handler = new FieldListHandler(new FieldListJob($db, $this->createMock(JobQueue::class), $this->registry()));
        $context = new JobContext($this->createMock(JobQueue::class), 'j1', 'worker-1');
        try {
            $handler->handle(new Job(['payload' => json_encode(['listId' => 'l1']), 'attempts' => 2, 'maxAttempts' => 2]), $context);
            $this->fail('The store failure should end the attempt.');
        } catch (\RuntimeException $stored) {
        }
        $this->assertNull($this->update(), 'The failed store is rolled back with the attempt.');

        foreach ($context->failureCallbacks() as $callback) {
            $callback(new JobFailure(JobFailure::DEAD, null, true, 'retryable', $stored->getMessage()));
        }

        $update = $this->update();
        $this->assertSame('failed', $update[1][0]);
        $this->assertSame('The list job failed: retryable: could not store the fields', $update[1][1]);
        $this->assertStringEndsWith('WHERE id = ? AND status = ?', $update[0]);
    }

    public function testTheCleanupDeletesRowsOlderThanADay()
    {
        $db = $this->db(null, null);
        $db->method('affectedRows')->willReturn(2);

        $removed = (new FieldListCleanup($db))->run(new \DateTimeImmutable('2026-12-29 10:00:00', new \DateTimeZone('UTC')));

        $this->assertSame(2, $removed);
        $this->assertStringContainsString('DELETE FROM integration_field_lists', $this->executed[0][0]);
        $this->assertSame(['2026-12-28 10:00:00'], $this->executed[0][1]);
    }

    public function testTheHandlersAndTheScheduleAreRegistered()
    {
        $this->assertSame('integration.fields', (new FieldListHandler())->kind());
        $this->assertSame('integrationfieldlist.cleanup', (new FieldListCleanupHandler())->kind());
        $schedules = require dirname(__DIR__, 3) . '/app/metadata/systemschedules.php';
        $this->assertSame('integrationfieldlist.cleanup', $schedules['integrationfieldlist.cleanup']['jobKind']);
        $this->assertSame('bulk', $schedules['integrationfieldlist.cleanup']['lane']);
    }

    private function runList($connector, string $status = 'active', bool $retried = false, string $key = CustomFieldsFakeConnector::KEY): bool
    {
        $this->executed = [];
        $cipher = new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $connection = [
            'id' => 'c1',
            'connectorKey' => $key,
            'connectorVersion' => '1',
            'config' => json_encode(['baseUrl' => 'https://fake.example.com']),
            'credentials' => json_encode(['token' => $cipher->encrypt('secret-token-1')]),
            'status' => $status,
        ];
        $job = new FieldListJob(
            $this->db(['id' => 'l1', 'connectionId' => 'c1', 'eventType' => 'item.created', 'status' => 'pending', 'dateCreated' => gmdate('Y-m-d H:i:s')], $connection),
            $this->createMock(JobQueue::class),
            new ConnectorRegistry([$key => ['1' => get_class($connector)]]),
            $cipher
        );

        return $job->run(['listId' => 'l1'], $retried);
    }

    /**
     * @return array|null The UPDATE of the field list: [sql, bind]
     */
    private function update()
    {
        foreach ($this->executed as $statement) {
            if (strpos($statement[0], 'UPDATE integration_field_lists ') === 0) {
                return $statement;
            }
        }

        return null;
    }

    private function db($list, $connection, bool $storeFails = false)
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchOne')->willReturnCallback(function ($sql) use ($list, $connection) {
            return (strpos($sql, 'integration_field_lists') !== false ? $list : $connection) ?? [];
        });
        $db->method('execute')->willReturnCallback(function ($sql, $bind = []) use ($storeFails) {
            if ($storeFails && ($bind[0] ?? null) === 'done') {
                throw new \RuntimeException('could not store the fields');
            }
            $this->executed[] = [$sql, $bind];

            return true;
        });

        return $db;
    }
}
