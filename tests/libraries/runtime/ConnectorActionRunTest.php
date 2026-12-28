<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Execution\IntegrationExecuteJob;
use Gaia\Libraries\Integrations\Execution\IntegrationExecution;
use Gaia\Libraries\Runtime\Handlers\IntegrationExecuteHandler;
use Gaia\Libraries\Runtime\Handlers\WorkflowResumeHandler;
use Gaia\Libraries\Runtime\Handlers\WorkflowStepHandler;
use Gaia\Libraries\Runtime\JobFailurePolicy;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobNotifications;
use Gaia\Libraries\Runtime\LeaseReaper;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Runtime\Worker;
use Gaia\Libraries\Runtime\WorkerSignals;
use Gaia\Libraries\Utils\SettingsCipher;
use Gaia\Libraries\Workflows\ConnectorAction;
use Gaia\Libraries\Workflows\ConnectorOperations;
use Gaia\Libraries\Workflows\ConnectorStepResumer;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\QueuedStepResumer;
use Gaia\Libraries\Workflows\RunJournal;
use Gaia\Libraries\Workflows\RunNotices;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowKind;
use Gaia\Libraries\Workflows\WorkflowResumeJob;
use Gaia\Libraries\Workflows\WorkflowStatus;
use Gaia\Libraries\Workflows\WorkflowStep;
use Gaia\Libraries\Workflows\WorkflowStepJob;
use Gaia\Libraries\Workflows\WorkflowStepQueue;
use Gaia\Tests\Libraries\Integrations\FakeConnector;
use Gaia\Tests\Libraries\Workflows\InMemoryWorkflowVersions;
use Phalcon\Db\Enum;
use Phalcon\Logger\Adapter\Stream as StreamAdapter;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Acceptance tests for the connector_action node (Workflows D-015) on the test database: a worker takes an integration
 * flow's steps, the connector step queues its integration.execute job with its wait, the job calls the fake connector
 * and resumes the step through a workflow.resume job, which goes on by `done`, by a business outcome's port, or through
 * the step's error ports. The graph reader is a stub that answers only for this test's workflow; the test deletes its
 * own rows afterwards.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorActionRunTest extends TestCase
{
    private $db;
    private $control;
    private string $workspace;
    private string $workflowId;
    private string $connectionId;
    private SettingsCipher $cipher;
    private InMemoryWorkflowVersions $versions;
    private array $workflow = [];

    protected function setUp(): void
    {
        $di = \Phalcon\Di\Di::getDefault();
        $this->db = $di->getShared('db');
        $this->control = $di->get('db');
        $this->workspace = create_guid();
        $this->workflowId = 'wf-connector-' . substr(md5(uniqid('', true)), 0, 12);
        $this->cipher = new SettingsCipher(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $this->versions = new InMemoryWorkflowVersions();
        $this->connectionId = $this->connection();
    }

    protected function tearDown(): void
    {
        foreach ([$this->db, $this->control] as $db) {
            if ($db->isUnderTransaction()) {
                $db->rollback();
            }
        }
        $runs = 'SELECT id FROM workflow_runs WHERE "workflowId" = ?';
        $this->db->execute(
            'DELETE FROM job_attempts WHERE "jobId" IN (SELECT id FROM jobs WHERE "runId" IN (' . $runs . ')'
            . ' OR "stepId" IN (SELECT id FROM workflow_run_steps WHERE "runId" IN (' . $runs . ')))',
            [$this->workflowId, $this->workflowId]
        );
        $this->db->execute(
            'DELETE FROM jobs WHERE "runId" IN (' . $runs . ') OR "stepId" IN'
            . ' (SELECT id FROM workflow_run_steps WHERE "runId" IN (' . $runs . '))',
            [$this->workflowId, $this->workflowId]
        );
        $this->db->execute('DELETE FROM workflow_run_steps WHERE "runId" IN (' . $runs . ')', [$this->workflowId]);
        $this->db->execute('DELETE FROM run_tokens WHERE "runId" IN (' . $runs . ')', [$this->workflowId]);
        $this->db->execute('DELETE FROM workflow_runs WHERE "workflowId" = ?', [$this->workflowId]);
        $this->db->execute('DELETE FROM integration_deliveries WHERE "connectionId" = ?', [$this->connectionId]);
        $this->db->execute('DELETE FROM integration_links WHERE "connectionId" = ?', [$this->connectionId]);
        $this->db->execute('DELETE FROM integration_connections WHERE id = ?', [$this->connectionId]);
        $this->control->close();
    }

    /**
     * Acceptance: the step waits and queues integration.execute on the external lane, keyed apart from its resume,
     * with the step id as the call's idempotency key; the call's output resumes the step by `done`, and the steps after
     * it read the output as `step`.
     */
    public function testTheOperationsOutputContinuesTheRunOnDone()
    {
        $runId = $this->start(['name' => 'alpha']);

        $this->drain(['internal', 'external', 'internal']);

        $call = $this->stepAt($runId, 'call');
        $this->assertSame(
            ['connectionId' => $this->connectionId, 'operation' => 'create_item', 'sideEffect' => 'external_write'],
            json_decode($call['outputs'], true)[ConnectorAction::KEY]
        );
        $job = $this->db->fetchOne(
            'SELECT * FROM jobs WHERE "stepId" = ? AND kind = ?',
            Enum::FETCH_ASSOC,
            [$call['id'], IntegrationExecuteJob::KIND]
        );
        $this->assertSame(['external', 'integration.execute:' . $call['id']], [$job['lane'], $job['idempotencyKey']]);
        $this->assertSame($call['id'], json_decode($job['payload'], true)['idempotencyKey']);
        $this->assertSame(['name' => 'alpha'], json_decode($job['payload'], true)['input']);
        $this->assertSame('succeeded', $job['status']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $this->assertSame(['completed', 'done'], [$call['status'], $call['port']]);
        $this->assertNotNull($this->stepAt($runId, 'finished'));
        $this->assertSame('item-alpha', (new RunJournal())->lastAnswer($runId, 1000)['id'] ?? null);
    }

    /**
     * Acceptance (Workflows D-013): a connector step records the time its call took when it resumes and the size of
     * its payload; a pure step records no database writes.
     */
    public function testStepsRecordTheirCostMeasures()
    {
        $runId = $this->start(['name' => 'alpha']);

        $this->drain(['internal', 'external', 'internal']);

        $call = $this->stepAt($runId, 'call');
        $delivery = $this->db->fetchOne(
            'SELECT "durationMs" FROM integration_deliveries WHERE "connectionId" = ?',
            Enum::FETCH_ASSOC,
            [$this->connectionId]
        );
        $this->assertNotNull($call['externalMs']);
        $this->assertSame((int) $delivery['durationMs'], (int) $call['externalMs']);
        $this->assertSame(strlen($call['inputs']) + strlen($call['outputs']), (int) $call['payloadBytes']);
        $finished = $this->stepAt($runId, 'finished');
        $this->assertEquals(0, $finished['dbWrites']);
        $this->assertNotNull($finished['dbWrites']);
        $this->assertNull($finished['externalMs']);
    }

    /**
     * Acceptance (Integrations D-014): a step's call names its run's record, so a create links it, a later update of
     * the same record reaches the same remote record without the flow passing its id, and another create goes on by
     * already_linked without a call.
     */
    public function testACreateThenAnUpdateOfTheSameRecordReachTheSameRemoteRecord()
    {
        $issue = create_guid();
        $created = $this->start(['title' => 'alpha'], 'create_record', [], ['Issue', $issue]);
        $this->drain(['internal', 'external', 'internal']);
        $updated = $this->start(['title' => 'renamed'], 'update_record', [], ['Issue', $issue]);
        $this->drain(['internal', 'external', 'internal']);
        $again = $this->start(['title' => 'beta'], 'create_record', [], ['Issue', $issue]);
        $this->drain(['internal', 'external', 'internal']);

        $job = $this->db->fetchOne(
            'SELECT payload FROM jobs WHERE "stepId" = ? AND kind = ?',
            Enum::FETCH_ASSOC,
            [$this->stepAt($created, 'call')['id'], IntegrationExecuteJob::KIND]
        );
        $this->assertSame(['entityType' => 'Issue', 'localId' => $issue], json_decode($job['payload'], true)['link']);
        $this->assertSame(['completed', 'done'], [$this->stepAt($updated, 'call')['status'], $this->stepAt($updated, 'call')['port']]);
        $this->assertSame('rec-alpha', (new RunJournal())->lastAnswer($updated, 1000)['remoteId'] ?? null);
        $this->assertSame('already_linked', $this->stepAt($again, 'call')['port']);
        $this->assertNotNull($this->stepAt($again, 'existed'));
        $this->assertSame(2, (int) $this->db->fetchColumn(
            'SELECT count(*) FROM integration_deliveries WHERE "connectionId" = ?',
            [$this->connectionId]
        ), 'the second create made no call');
    }

    /**
     * A node whose linkRecord setting is false names no record; nor does a run without one.
     */
    public function testACallNamesNoRecordWhenSwitchedOffOrTheRunHasNone()
    {
        $off = $this->start(['name' => 'gamma'], 'create_item', ['linkRecord' => false], ['Issue', create_guid()]);
        $this->drain(['internal', 'external', 'internal']);
        $none = $this->start(['name' => 'delta']);
        $this->drain(['internal', 'external', 'internal']);

        foreach ([$off, $none] as $runId) {
            $job = $this->db->fetchOne(
                'SELECT payload FROM jobs WHERE "stepId" = ? AND kind = ?',
                Enum::FETCH_ASSOC,
                [$this->stepAt($runId, 'call')['id'], IntegrationExecuteJob::KIND]
            );
            $this->assertArrayNotHasKey('link', json_decode($job['payload'], true));
        }
    }

    /**
     * Acceptance: a business outcome the operation declares resumes the step by its own port.
     */
    public function testABusinessOutcomeContinuesTheRunOnItsPort()
    {
        $runId = $this->start(['name' => 'beta', 'exists' => true]);

        $this->drain(['internal', 'external', 'internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $this->assertSame(['completed', 'already_exists'], [
            $this->stepAt($runId, 'call')['status'], $this->stepAt($runId, 'call')['port'],
        ]);
        $this->assertNotNull($this->stepAt($runId, 'existed'));
        $this->assertNull($this->stepAt($runId, 'finished'));
    }

    /**
     * Acceptance: a call that needs attention is dead at once and resumes the step with its class: the step is
     * journaled failed with its class and message and the run goes on by `error:needs_attention`.
     */
    public function testACallThatNeedsAttentionContinuesTheRunOnItsErrorPort()
    {
        $runId = $this->start(['name' => 'gamma', 'status' => 401]);

        $this->drain(['internal', 'external', 'internal']);

        $this->assertSame('completed', $this->runRow($runId)['status']);
        $call = $this->stepAt($runId, 'call');
        $this->assertSame(['failed', 'error:needs_attention', 'Fake system answered 401.'], [
            $call['status'], $call['port'], $call['error'],
        ]);
        $this->assertSame(
            ['class' => 'needs_attention', 'message' => 'Fake system answered 401.'],
            json_decode($call['outputs'], true)
        );
        $this->assertNotNull($this->stepAt($runId, 'attention'));
        $this->assertSame('needs_attention', $this->db->fetchColumn(
            'SELECT status FROM integration_connections WHERE id = ?',
            [$this->connectionId]
        ));
    }

    /**
     * A failed call that no error port catches (non_retryable, with only error:needs_attention connected) fails the
     * run with its message (Workflows D-008).
     */
    public function testAFailedCallWithoutAnErrorEdgeFailsTheRun()
    {
        $runId = $this->start(['name' => 'delta', 'status' => 422]);

        $this->drain(['internal', 'external', 'internal']);

        $run = $this->runRow($runId);
        $this->assertSame(['failed', 'Fake system answered 422.'], [$run['status'], $run['error']]);
        $call = $this->stepAt($runId, 'call');
        $this->assertSame(['failed', null], [$call['status'], $call['port']]);
    }

    /**
     * A connection that is gone fails the step when it is taken, before anything is called.
     */
    public function testAStepWhoseConnectionIsGoneFailsBeforeCalling()
    {
        $this->db->execute('UPDATE integration_connections SET deleted = true WHERE id = ?', [$this->connectionId]);
        $runId = $this->start(['name' => 'eps']);

        $this->drain(['internal', 'external']);

        $this->assertSame('failed', $this->runRow($runId)['status']);
        $this->assertSame([], $this->db->fetchAll(
            'SELECT id FROM jobs WHERE "runId" = ? AND kind = ?',
            Enum::FETCH_ASSOC,
            [$runId, IntegrationExecuteJob::KIND]
        ));
    }

    /**
     * Publish the flow (trigger → call; done → finished, already_exists → existed, error:needs_attention → attention),
     * start a run and queue its trigger step.
     *
     * @param array $inputs The connector step's inputs
     * @return string The run's id
     */
    private function start(array $inputs, string $operation = 'create_item', array $settings = [], ?array $entity = null): string
    {
        $nodes = [
            $this->node('trigger', 'trigger', 'issue.status.changed', []),
            $this->node('call', 'action', ConnectorAction::KIND, [
                'connection' => 'Fake',
                'operation' => $operation,
                'inputs' => $inputs,
            ] + $settings),
            $this->node('finished', 'action', 'end', []),
            $this->node('existed', 'action', 'end', []),
            $this->node('attention', 'action', 'end', []),
        ];
        $edges = [
            ['id' => 'e1', 'fromNodeId' => 'trigger', 'fromPort' => 'next', 'toNodeId' => 'call'],
            ['id' => 'e2', 'fromNodeId' => 'call', 'fromPort' => 'done', 'toNodeId' => 'finished'],
            ['id' => 'e3', 'fromNodeId' => 'call', 'fromPort' => 'already_exists', 'toNodeId' => 'existed'],
            ['id' => 'e4', 'fromNodeId' => 'call', 'fromPort' => 'error:needs_attention', 'toNodeId' => 'attention'],
            ['id' => 'e5', 'fromNodeId' => 'call', 'fromPort' => 'already_linked', 'toNodeId' => 'existed'],
        ];
        $this->workflow = ['nodes' => $nodes, 'edges' => $edges];
        $version = $this->versions->publish($this->workflowId, $nodes, $edges);

        $runId = create_guid();
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "workflowVersionId", "triggerNodeId",'
            . ' "projectId", depth, status, inputs, "startedAt", "dateCreated", "dateModified", deleted, "entityType",'
            . ' "entityId") VALUES (?, ?, ?, ?, \'trigger\', ?, 0, \'running\', ?, ?, ?, ?, false, ?, ?)',
            [
                $runId, $this->workflowId, $version['number'], $version['id'], create_guid(), '{}', $now, $now, $now,
                $entity[0] ?? null, $entity[1] ?? null,
            ]
        );
        $this->db->begin();
        (new WorkflowStepQueue(new PostgresJobQueue($this->db, new RuntimeConfig())))
            ->queue('issue.status.changed', $runId, 'trigger', 1, 1);
        $this->db->commit();

        return $runId;
    }

    /**
     * @param string[] $lanes Drained in turn
     * @return void
     */
    private function drain(array $lanes): void
    {
        foreach ($lanes as $lane) {
            $this->worker()->drain([$lane]);
        }
    }

    private function worker(): Worker
    {
        $config = new RuntimeConfig();
        $work = new PostgresJobQueue($this->db, $config);
        $registry = new ConnectorRegistry([FakeConnector::KEY => [FakeConnector::VERSION => FakeConnector::class]]);
        $steps = new WorkflowStepJob(
            $this->db,
            $work,
            new WorkflowStep(
                null,
                null,
                null,
                null,
                null,
                null,
                new ConnectorAction(new ConnectorOperations($registry), new ExpressionResolver())
            ),
            $this->graph(),
            null,
            null,
            $this->versions
        );
        $execution = new IntegrationExecution(
            $this->db,
            $registry,
            new ConnectorStepResumer(new QueuedStepResumer($work)),
            new ConnectionCredentials($this->cipher)
        );

        return new Worker(
            new PostgresJobQueue($this->control, $config),
            $work,
            $this->db,
            new JobNotifications($this->control),
            new JobHandlers([
                new WorkflowStepHandler($steps, new RunNotices()),
                new WorkflowResumeHandler(
                    new WorkflowResumeJob($this->db, $work, $this->graph(), null, $this->versions),
                    new RunNotices()
                ),
                new IntegrationExecuteHandler($execution),
            ]),
            $config,
            new WorkerSignals(25),
            new LeaseReaper($this->control, $config, new JobFailurePolicy($config)),
            new Logger('test', ['local' => new StreamAdapter('php://memory')]),
            'test-worker'
        );
    }

    /**
     * @return WorkflowGraphReader This test's integration flow, in this test's workspace
     */
    private function graph(): WorkflowGraphReader
    {
        $workflowId = $this->workflowId;
        $workspace = $this->workspace;
        $graph = &$this->workflow;

        return new class ($workflowId, $workspace, $graph) extends WorkflowGraphReader {
            private $id;
            private $workspace;
            private $graph;

            public function __construct(string $id, string $workspace, array &$graph)
            {
                $this->id = $id;
                $this->workspace = $workspace;
                $this->graph = &$graph;
            }

            public function workflow($workflowId)
            {
                return $workflowId === $this->id ? [
                    'id' => $this->id, 'name' => $this->id, 'status' => WorkflowStatus::ACTIVE, 'version' => 1,
                    'ownerId' => null, 'createdUser' => '1', 'scope' => [], 'allowWorkflowTriggers' => true,
                    'selfTriggerLimit' => 0, 'kind' => WorkflowKind::INTEGRATION_FLOW, 'workspaceId' => $this->workspace,
                ] : null;
            }

            public function nodes($workflowId)
            {
                return $workflowId === $this->id ? $this->graph['nodes'] : [];
            }

            public function edges($workflowId)
            {
                return $workflowId === $this->id ? $this->graph['edges'] : [];
            }
        };
    }

    /**
     * An active fake connection named `Fake` in this test's workspace.
     *
     * @return string Its id
     */
    private function connection(): string
    {
        $id = create_guid();
        $this->db->execute(
            'INSERT INTO integration_connections (id, "workspaceId", "connectorKey", "connectorVersion", name, credentials,'
            . ' config, status, "failureStreak", deleted, "createdUser", "createdUserName", "modifiedUser",'
            . ' "modifiedUserName", "dateCreated", "dateModified") VALUES (?, ?, ?, ?, \'Fake\', ?, ?, \'active\', 0,'
            . ' false, \'1\', \'Admin\', \'1\', \'Admin\', now(), now())',
            [
                $id,
                $this->workspace,
                FakeConnector::KEY,
                FakeConnector::VERSION,
                json_encode(['token' => $this->cipher->encrypt(FakeConnector::VALID_TOKEN)]),
                json_encode(['baseUrl' => 'https://fake.example.com']),
            ]
        );

        return $id;
    }

    private function node(string $id, string $category, string $kind, array $config): array
    {
        return ['id' => $id, 'name' => $id, 'category' => $category, 'kind' => $kind, 'config' => $config];
    }

    private function runRow(string $runId): array
    {
        return $this->db->fetchOne('SELECT * FROM workflow_runs WHERE id = ?', Enum::FETCH_ASSOC, [$runId]);
    }

    private function stepAt(string $runId, string $nodeId): ?array
    {
        $step = $this->db->fetchOne(
            'SELECT * FROM workflow_run_steps WHERE "runId" = ? AND "nodeId" = ? ORDER BY sequence DESC',
            Enum::FETCH_ASSOC,
            [$runId, $nodeId]
        );

        return $step ?: null;
    }
}
