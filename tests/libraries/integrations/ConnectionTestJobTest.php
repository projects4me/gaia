<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\Jobs\ConnectionTestJob;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Runtime\JobQueue;
use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RetryableJobError;
use Gaia\Libraries\Utils\SettingsCipher;
use Phalcon\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests the `integration.test` job (Integrations D-005) with the fake connector and a fake connection.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionTestJobTest extends TestCase
{
    /**
     * @var array[] The statements the fake connection ran: [sql, bind]
     */
    private $executed = [];

    private ?SettingsCipher $cipher = null;

    protected function setUp(): void
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            $this->markTestSkipped('libsodium is not available in this PHP runtime');
        }
        $this->cipher = new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    }

    public function testTheJobIsQueuedOnTheExternalLaneOncePerTestAndPerConnection()
    {
        $queued = [];
        $jobs = $this->createMock(JobQueue::class);
        $jobs->method('enqueue')->willReturnCallback(function (NewJob $job) use (&$queued) {
            $queued[] = $job;

            return [];
        });

        (new ConnectionTestJob($this->db(null, null), $jobs))->queue('t1', 'c1');

        $this->assertSame('external', $queued[0]->lane());
        $this->assertSame('integration.test', $queued[0]->kind());
        $this->assertSame('integration.test:t1', $queued[0]->idempotencyKey());
        $this->assertSame('connection:c1', $queued[0]->concurrencyKey());
        $this->assertSame(['testId' => 't1'], json_decode($queued[0]->payload(), true));
    }

    public function testAPassStoresPassedActivatesTheConnectionAndClearsTheStreak()
    {
        $this->assertTrue($this->runTest(['token' => 'valid-token'], 'items:read,items:write'));

        $this->assertSame('passed', $this->update('integration_connection_tests')[1][0]);
        $statements = array_column($this->executed, 0);
        $this->assertCount(1, preg_grep('/"failureStreak" = 0/', $statements));
        $this->assertSame(['active', 'needs_attention'], [$this->update('integration_connections')[1][0], $this->update('integration_connections')[1][3]]);
    }

    public function testRefusedCredentialsStoreFailedAndFlagTheConnection()
    {
        $this->runTest(['token' => 'wrong'], 'items:read,items:write');

        $test = $this->update('integration_connection_tests')[1];
        $this->assertSame('failed', $test[0]);
        $this->assertSame('The API token was refused.', $test[1]);
        $this->assertSame('needs_attention', $this->update('integration_connections')[1][0]);
        $this->assertCount(0, preg_grep('/"failureStreak" = 0/', array_column($this->executed, 0)));
    }

    public function testMissingScopesFailTheTestWithoutFlaggingTheConnection()
    {
        $this->runTest(['token' => 'valid-token'], 'items:read');

        $test = $this->update('integration_connection_tests')[1];
        $this->assertSame('failed', $test[0]);
        $this->assertSame('["items:write"]', $test[2]);
        $this->assertNull($this->update('integration_connections'));
    }

    public function testAConnectorErrorOf401FailsTheTestAndFlagsTheConnectionWithoutTheSecret()
    {
        $connector = new class extends FakeConnector {
            public function test(\Gaia\Libraries\Integrations\ConnectorConnection $connection): \Gaia\Libraries\Integrations\ConnectionTestResult
            {
                throw \Gaia\Libraries\Integrations\ConnectorError::fromHttpStatus(401, 'Bad token ' . $connection->secret('token'));
            }
        };

        $this->runTest(['token' => 'sekret-value'], '', $connector);

        $test = $this->update('integration_connection_tests')[1];
        $this->assertSame('failed', $test[0]);
        $this->assertSame('Bad token ***', $test[1]);
        $this->assertSame('needs_attention', $this->update('integration_connections')[1][0]);
    }

    public function testARetryableConnectorErrorPropagatesForARetry()
    {
        $connector = new class extends FakeConnector {
            public function test(\Gaia\Libraries\Integrations\ConnectorConnection $connection): \Gaia\Libraries\Integrations\ConnectionTestResult
            {
                throw \Gaia\Libraries\Integrations\ConnectorError::fromHttpStatus(503, 'Down');
            }
        };

        $this->expectException(RetryableJobError::class);
        $this->runTest(['token' => 'valid-token'], '', $connector);
    }

    public function testARetryableConnectorErrorOnTheLastAttemptStoresFailed()
    {
        $connector = new class extends FakeConnector {
            public function test(\Gaia\Libraries\Integrations\ConnectorConnection $connection): \Gaia\Libraries\Integrations\ConnectionTestResult
            {
                throw \Gaia\Libraries\Integrations\ConnectorError::fromHttpStatus(503, 'Down');
            }
        };

        $this->assertTrue($this->runTest(['token' => 'valid-token'], '', $connector, true));
        $this->assertSame('failed', $this->update('integration_connection_tests')[1][0]);
        $this->assertNull($this->update('integration_connections'));
    }

    public function testATestNoLongerQueuedIsLeftAlone()
    {
        $job = new ConnectionTestJob($this->db(['id' => 't1', 'connectionId' => 'c1', 'status' => 'passed'], null), $this->createMock(JobQueue::class));

        $this->assertFalse($job->run(['testId' => 't1']));
        $this->assertSame([], $this->executed);
    }

    public function testADeletedConnectionFailsTheTest()
    {
        $job = new ConnectionTestJob(
            $this->db(['id' => 't1', 'connectionId' => 'c1', 'status' => 'queued'], null),
            $this->createMock(JobQueue::class)
        );

        $this->assertTrue($job->run(['testId' => 't1']));
        $this->assertSame('failed', $this->update('integration_connection_tests')[1][0]);
    }

    public function testAPayloadWithoutATestIdIsNonRetryable()
    {
        $this->expectException(NonRetryableJobError::class);
        (new ConnectionTestJob($this->db(null, null), $this->createMock(JobQueue::class)))->run([]);
    }

    /**
     * @param  array                $secrets
     * @param  string               $scopes
     * @param  FakeConnector|null   $connector
     * @return bool
     */
    private function runTest(array $secrets, string $scopes, ?FakeConnector $connector = null, bool $lastAttempt = false): bool
    {
        $sealed = [];
        foreach ($secrets as $name => $value) {
            $sealed[$name] = $this->cipher->encrypt($value);
        }
        $connection = [
            'id' => 'c1',
            'connectorKey' => 'fake',
            'connectorVersion' => '1',
            'config' => json_encode(['baseUrl' => 'https://fake.example.com', 'scopes' => $scopes]),
            'credentials' => json_encode($sealed),
            'status' => 'active',
        ];
        $registry = $connector === null
            ? ConnectorRegistry::fromFile(__DIR__ . '/fixtures/integrations.php')
            : new ConnectorRegistry(['fake' => ['1' => get_class($connector)]]);
        $job = new ConnectionTestJob(
            $this->db(['id' => 't1', 'connectionId' => 'c1', 'status' => 'queued'], $connection),
            $this->createMock(JobQueue::class),
            $registry,
            $this->cipher
        );

        return $job->run(['testId' => 't1'], $lastAttempt);
    }

    /**
     * The first UPDATE of a table.
     *
     * @param  string $table
     * @return array|null [sql, bind]
     */
    private function update(string $table)
    {
        foreach ($this->executed as $statement) {
            if (strpos($statement[0], "UPDATE {$table} ") === 0) {
                return $statement;
            }
        }

        return null;
    }

    /**
     * @param  array|null $test       The test row the lookup finds.
     * @param  array|null $connection The connection row the lookup finds.
     * @return AdapterInterface
     */
    private function db($test, $connection)
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchOne')->willReturnCallback(function ($sql) use ($test, $connection) {
            return (strpos($sql, 'integration_connection_tests') !== false ? $test : $connection) ?? [];
        });
        $db->method('execute')->willReturnCallback(function ($sql, $bind = []) {
            $this->executed[] = [$sql, $bind];

            return true;
        });

        return $db;
    }
}
