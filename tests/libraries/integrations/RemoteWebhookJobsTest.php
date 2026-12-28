<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Execution\ConnectionHealth;
use Gaia\Libraries\Integrations\Execution\ConnectionKeyHolds;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookCalls;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookJobs;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookRegistration;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookRemoval;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookRows;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobDeferred;
use Gaia\Libraries\Runtime\JobFailure;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests the `integration.webhook.register` and `integration.webhook.remove` jobs (Integrations D-017) with the fake
 * connector that registers webhooks, a fake connection row and the webhook rows replaced.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteWebhookJobsTest extends TestCase
{
    private const TOKEN = 'valid-token';

    private SettingsCipher $cipher;

    /**
     * @var array[] The writes on the webhook rows: [method, ...arguments]
     */
    private array $writes = [];

    protected function setUp(): void
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            $this->markTestSkipped('libsodium is not available in this PHP runtime');
        }
        $this->cipher = new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        WebhookRegisteringFakeConnector::$calls = [];
        WebhookRegisteringFakeConnector::$failure = null;
    }

    protected function tearDown(): void
    {
        WebhookRegisteringFakeConnector::$failure = null;
    }

    public function testTheJobsAreQueuedOnTheExternalLaneUnderTheConnectionAndWorkspaceKeys()
    {
        $queued = [];
        $queue = $this->createMock(JobQueue::class);
        $queue->method('enqueue')->willReturnCallback(function (NewJob $job) use (&$queued) {
            $queued[] = $job;

            return [];
        });

        $jobs = new RemoteWebhookJobs($queue);
        $jobs->register('h1', 'c1', 'w1');
        $jobs->remove('h1', 'c1', 'w1');

        $this->assertSame(['integration.webhook.register', 'integration.webhook.remove'], [$queued[0]->kind(), $queued[1]->kind()]);
        foreach ($queued as $job) {
            $this->assertSame('external', $job->lane());
            $this->assertSame($job->kind() . ':h1', $job->idempotencyKey());
            $this->assertSame('connection:c1', $job->concurrencyKey());
            $this->assertSame('workspace:w1', $job->groupKey());
            $this->assertSame(['webhookId' => 'h1'], json_decode($job->payload(), true));
        }
    }

    public function testRegisteringAPendingWebhookStoresTheRemoteIdAndActivatesIt()
    {
        $this->registration($this->webhook('pending'))->run(['webhookId' => 'h1'], $this->context());

        // The remote is given the row's id as the webhook marker (D-018), so its handshake names the row.
        $this->assertSame([['registerWebhook', 'board-1', 'https://gaia.example.com/hook?webhook=h1']], WebhookRegisteringFakeConnector::$calls);
        $this->assertSame([['activate', 'h1', 'hook-board-1']], $this->writes);
    }

    public function testRegisteringHoldsTheRowForKeyShareNotTheStatusLock()
    {
        $rows = $this->createMock(RemoteWebhookRows::class);
        $rows->expects($this->never())->method('lock');
        $rows->expects($this->once())->method('claim')->with('h1')->willReturn($this->webhook('pending'));
        $rows->expects($this->once())->method('activate')->with('h1', 'hook-board-1');

        (new RemoteWebhookRegistration($rows, $this->calls([])))->run(['webhookId' => 'h1'], $this->context());
    }

    public function testTheRegisterJobHoldsTheRowForKeyShareWhileStatusWritersLockItForUpdate()
    {
        $sql = [];
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchOne')->willReturnCallback(function (string $statement, $mode, array $values) use (&$sql) {
            $sql[] = [$statement, $values];
            return ['id' => 'h1', 'status' => 'pending'];
        });
        $db->method('fetchAll')->willReturnCallback(function (string $statement, $mode, array $values) use (&$sql) {
            $sql[] = [$statement, $values];
            return [];
        });
        $rows = new RemoteWebhookRows($db);

        $this->assertSame(['id' => 'h1', 'status' => 'pending'], $rows->claim('h1'));
        $rows->lockForStatusChange('h1');
        $rows->lockLiveForStatusChange('c1');
        $rows->lock('h1');

        $this->assertSame(['SELECT pg_advisory_xact_lock(hashtext(?))', ['integration.webhook.register:h1']], $sql[0]);
        $this->assertStringEndsWith('FOR KEY SHARE', $sql[1][0]);
        $this->assertStringEndsWith('FOR UPDATE', $sql[2][0]);
        $this->assertStringEndsWith('ORDER BY id FOR UPDATE', $sql[3][0]);
        $this->assertSame(['c1', 'pending', 'active'], $sql[3][1]);
        $this->assertStringEndsWith('FOR UPDATE', $sql[4][0]);
    }

    public function testARetryableFailureRetriesAndOnlyTheDeadJobStoresTheMaskedError()
    {
        WebhookRegisteringFakeConnector::$failure = ConnectorError::retryable('The remote is down', null, 503);
        $context = $this->context();
        try {
            $this->registration($this->webhook('pending'))->run(['webhookId' => 'h1'], $context);
            $this->fail('A retryable failure should be thrown');
        } catch (RetryableJobError $error) {
            $this->assertStringNotContainsString(self::TOKEN, $error->getMessage());
            $this->assertStringContainsString('The remote is down', $error->getMessage());
        }
        $this->assertSame([], $this->writes);

        $this->failAttempt($context, JobFailure::QUEUED, $error->getMessage());
        $this->assertSame([], $this->writes);

        $this->failAttempt($context, JobFailure::DEAD, $error->getMessage() . ' ' . self::TOKEN);
        $this->assertSame('fail', $this->writes[0][0]);
        $this->assertSame(['h1', 'pending'], [$this->writes[0][1], $this->writes[0][2]]);
        $this->assertStringStartsWith(RemoteWebhookRegistration::FAILED_PREFIX . 'The remote is down', $this->writes[0][3]);
        $this->assertStringNotContainsString(self::TOKEN, $this->writes[0][3]);
    }

    public function testARefusalIsNonRetryable()
    {
        WebhookRegisteringFakeConnector::$failure = ConnectorError::nonRetryable('Board not found', null, 404);

        $this->expectException(NonRetryableJobError::class);
        $this->registration($this->webhook('pending'))->run(['webhookId' => 'h1'], $this->context());
    }

    public function testAWebhookNoLongerPendingOrGoneIsLeftAlone()
    {
        foreach ([$this->webhook('removing'), null] as $webhook) {
            $this->registration($webhook)->run(['webhookId' => 'h1'], $this->context());
        }

        $this->assertSame([], WebhookRegisteringFakeConnector::$calls);
        $this->assertSame([], $this->writes);
    }

    public function testADeletedConnectionFailsTheWebhook()
    {
        $this->registration($this->webhook('pending'), null)->run(['webhookId' => 'h1'], $this->context());

        $this->assertSame([['fail', 'h1', 'pending', RemoteWebhookRegistration::CONNECTION_GONE]], $this->writes);
    }

    public function testAPausedConnectionOrOpenCircuitDefersTheJobWithoutACall()
    {
        $held = [
            $this->connection(['status' => 'paused']),
            $this->connection(['circuitState' => 'open', 'circuitRetryAt' => gmdate('Y-m-d H:i:s', time() + 600)]),
        ];
        foreach ($held as $connection) {
            try {
                $this->registration($this->webhook('pending'), $connection)->run(['webhookId' => 'h1'], $this->context());
                $this->fail('The job should be deferred');
            } catch (JobDeferred $deferred) {
                $this->assertSame('connection:c1', $deferred->key());
            }
        }
        $this->assertSame([], WebhookRegisteringFakeConnector::$calls);
    }

    public function testAConnectionNeedingAttentionOrAConnectorWithoutWebhooksRefusesTheJob()
    {
        foreach ([['status' => 'needs_attention'], ['connectorKey' => 'fake']] as $values) {
            try {
                $this->registration($this->webhook('pending'), $this->connection($values))->run(['webhookId' => 'h1'], $this->context());
                $this->fail('The job should be refused');
            } catch (NonRetryableJobError $refused) {
                $this->assertNotSame('', $refused->getMessage());
            }
        }
        $this->assertSame([], WebhookRegisteringFakeConnector::$calls);
    }

    public function testRemovingDeletesTheRemoteWebhookThenTheRow()
    {
        $this->removal($this->webhook('removing', 'hook-board-1'))->run(['webhookId' => 'h1'], $this->context());

        $this->assertSame([['removeWebhook', 'hook-board-1']], WebhookRegisteringFakeConnector::$calls);
        $this->assertSame([['removed', 'h1']], $this->writes);
    }

    public function testARemote404CountsAsRemoved()
    {
        WebhookRegisteringFakeConnector::$failure = ConnectorError::fromHttpStatus(404, 'No such webhook');

        $this->removal($this->webhook('removing', 'hook-board-1'))->run(['webhookId' => 'h1'], $this->context());

        $this->assertSame([['removed', 'h1']], $this->writes);
    }

    public function testAFailedRemovalRetriesAndTheDeadJobFailsTheWebhookMasked()
    {
        WebhookRegisteringFakeConnector::$failure = ConnectorError::retryable('Server error', null, 500);
        $context = $this->context();
        try {
            $this->removal($this->webhook('removing', 'hook-board-1'))->run(['webhookId' => 'h1'], $context);
            $this->fail('A retryable failure should be thrown');
        } catch (RetryableJobError $error) {
            $this->assertStringNotContainsString(self::TOKEN, $error->getMessage());
        }
        $this->assertSame([], $this->writes);

        $this->failAttempt($context, JobFailure::DEAD, $error->getMessage());
        $this->assertSame(['fail', 'h1', 'removing'], array_slice($this->writes[0], 0, 3));
        $this->assertStringStartsWith(RemoteWebhookRemoval::FAILED_PREFIX . 'Server error', $this->writes[0][3]);
    }

    public function testAWebhookNeverRegisteredOrWithoutItsConnectionIsRemovedWithoutACall()
    {
        $this->removal($this->webhook('removing'))->run(['webhookId' => 'h1'], $this->context());
        $this->removal($this->webhook('removing', 'hook-board-1'), null)->run(['webhookId' => 'h1'], $this->context());

        $this->assertSame([], WebhookRegisteringFakeConnector::$calls);
        $this->assertSame([['removed', 'h1'], ['removed', 'h1']], $this->writes);
    }

    public function testAWebhookWhoseConnectorCannotReachItsWebhooksIsRemovedWithoutACall()
    {
        foreach ([['connectorKey' => 'fake'], ['connectorKey' => 'unknown']] as $values) {
            $this->removal($this->webhook('removing', 'hook-board-1'), $this->connection($values))
                ->run(['webhookId' => 'h1'], $this->context());
        }

        $this->assertSame([], WebhookRegisteringFakeConnector::$calls);
        $this->assertSame([['removed', 'h1'], ['removed', 'h1']], $this->writes);
    }

    public function testAConnectionNeedingAttentionRefusesTheRemoval()
    {
        $this->expectException(NonRetryableJobError::class);

        $this->removal($this->webhook('removing', 'hook-board-1'), $this->connection(['status' => 'needs_attention']))
            ->run(['webhookId' => 'h1'], $this->context());
    }

    public function testRemovingLeavesAWebhookNotRemovingAlone()
    {
        $this->removal($this->webhook('active', 'hook-board-1'))->run(['webhookId' => 'h1'], $this->context());

        $this->assertSame([], WebhookRegisteringFakeConnector::$calls);
        $this->assertSame([], $this->writes);
    }

    public function testAPayloadWithoutAWebhookIdIsNonRetryable()
    {
        $this->expectException(NonRetryableJobError::class);
        $this->removal($this->webhook('removing'))->run([], $this->context());
    }

    private function registration(?array $webhook, ?array $connection = []): RemoteWebhookRegistration
    {
        return new RemoteWebhookRegistration($this->rows($webhook), $this->calls($connection));
    }

    private function removal(?array $webhook, ?array $connection = []): RemoteWebhookRemoval
    {
        return new RemoteWebhookRemoval($this->rows($webhook), $this->calls($connection));
    }

    private function webhook(string $status, ?string $remoteId = null): array
    {
        return [
            'id' => 'h1', 'connectionId' => 'c1', 'workspaceId' => 'w1', 'scope' => 'board-1',
            'callbackUrl' => 'https://gaia.example.com/hook', 'remoteWebhookId' => $remoteId, 'status' => $status,
        ];
    }

    private function connection(array $values = []): array
    {
        return $values + [
            'id' => 'c1', 'workspaceId' => 'w1', 'connectorKey' => 'fake-hooks', 'connectorVersion' => '1',
            'config' => json_encode(['baseUrl' => 'https://fake.example.com']),
            'credentials' => json_encode(['token' => $this->cipher->encrypt(self::TOKEN)]),
            'status' => 'active', 'failureStreak' => 0, 'circuitState' => 'closed', 'circuitRetryAt' => null,
        ];
    }

    /**
     * @param array|null $connection [] for the default connection, null for one that no longer exists
     */
    private function calls(?array $connection): RemoteWebhookCalls
    {
        $connections = $this->createMock(ConnectionHealth::class);
        $connections->method('find')->willReturn($connection === [] ? $this->connection() : $connection);

        return new RemoteWebhookCalls(
            new ConnectorRegistry([
                'fake' => ['1' => FakeConnector::class],
                'fake-hooks' => ['1' => WebhookRegisteringFakeConnector::class],
            ]),
            $connections,
            new ConnectionKeyHolds($this->createMock(AdapterInterface::class), $this->createMock(JobQueue::class)),
            new ConnectionCredentials($this->cipher)
        );
    }

    private function rows(?array $webhook): RemoteWebhookRows
    {
        $rows = $this->createMock(RemoteWebhookRows::class);
        $rows->method('lock')->willReturn($webhook);
        $rows->method('claim')->willReturn($webhook);
        foreach (['activate', 'fail', 'removed'] as $method) {
            $rows->method($method)->willReturnCallback(function (...$arguments) use ($method) {
                $this->writes[] = array_merge([$method], $arguments);
            });
        }

        return $rows;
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
}
