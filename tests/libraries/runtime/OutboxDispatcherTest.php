<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Runtime\NewJob;
use Gaia\Libraries\Runtime\OutboxDispatcher;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\EventRunStarter;
use Gaia\Libraries\Workflows\EventRuns;
use Gaia\Libraries\Workflows\LoopGuard;
use Gaia\Libraries\Workflows\TriggerMatcher;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowStatus;
use Gaia\Libraries\Telemetry\JsonLogFormatter;
use Gaia\Libraries\Telemetry\LogRedactor;
use Gaia\Libraries\Telemetry\LogScope;
use Gaia\Libraries\Telemetry\SecureFieldCatalog;
use Phalcon\Db\Enum;
use Phalcon\Logger\Adapter\Stream as StreamAdapter;
use Phalcon\Logger\Logger;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Integration tests for the dispatcher lane (Runtime D-005) on the test database: outbox rows become unique runs and
 * queued first-step jobs, with dispatchedAt set, in one transaction per row. The trigger matcher and the workflow
 * reader are stubs that answer only for this test's project and workflows, so the test writes and reads only its
 * own rows (and deletes them afterwards).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OutboxDispatcherTest extends TestCase
{
    private const TRACEPARENT = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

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
    private $project;

    /**
     * @var string[] workflowId => trigger nodeId, the triggers the stub matcher returns
     */
    private $triggers;

    /**
     * @var string
     */
    private $logFile;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->other = \Phalcon\Di\Di::getDefault()->get('db');
        $suffix = substr(md5(uniqid('', true)), 0, 12);
        $this->project = 'odt-project-' . $suffix;
        $this->triggers = ['odt-wf-a-' . $suffix => 'odt-node-a-' . $suffix, 'odt-wf-b-' . $suffix => 'odt-node-b-' . $suffix];
        $this->logFile = tempnam(sys_get_temp_dir(), 'dispatcher-log');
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
        $workflows = array_keys($this->triggers);
        $this->db->execute(
            'DELETE FROM jobs WHERE "runId" IN (SELECT id FROM workflow_runs WHERE "workflowId" IN (?, ?))',
            $workflows
        );
        $this->db->execute('DELETE FROM workflow_runs WHERE "workflowId" IN (?, ?)', $workflows);
        $this->db->execute('DELETE FROM outbox WHERE "projectId" = ?', [$this->project]);
        $this->db->close();
        $this->other->close();
        @unlink($this->logFile);
    }

    /**
     * Acceptance: an issue.status.changed row with two matching triggers becomes two runs, each with its first step
     * queued as a workflow.step job on the internal lane carrying the row's traceparent, and the row is dispatched.
     *
     * @return void
     */
    public function testAnEventWithTwoMatchingTriggersStartsTwoRunsAndQueuesTheirFirstSteps()
    {
        $eventId = $this->outbox();

        $this->dispatcher()->dispatchBatch(100);

        $this->assertNotNull($this->outboxRow($eventId)['dispatchedAt']);
        $runs = $this->runs();
        $this->assertCount(2, $runs);
        foreach ($runs as $run) {
            $this->assertSame($eventId, $run['eventId']);
            $this->assertSame('issue.status.changed', $run['eventName']);
            $this->assertSame($this->triggers[$run['workflowId']], $run['triggerNodeId']);
            $this->assertSame(7, (int) $run['workflowVersion']);
            $this->assertSame($run['workflowId'] . '-v7', $run['workflowVersionId'], 'pinned to the matched version');
            $this->assertSame('running', $run['status']);
            $this->assertSame('Issue', $run['entityType']);
            $this->assertSame($this->project, $run['projectId']);
            $this->assertSame(0, (int) $run['depth']);
            $inputs = json_decode($run['inputs'], true);
            $this->assertSame($eventId, $inputs['eventId']);
            $this->assertSame('issue.status.changed', $inputs['eventName']);

            $jobs = $this->jobs($run['id']);
            $this->assertCount(1, $jobs);
            $job = $jobs[0];
            $this->assertSame('internal', $job['lane']);
            $this->assertSame(EventRunStarter::STEP_KIND, $job['kind']);
            $this->assertSame('queued', $job['status']);
            $this->assertSame($run['id'] . ':1', $job['idempotencyKey']);
            $this->assertSame(self::TRACEPARENT, $job['traceparent']);
            $this->assertSame(
                ['runId' => $run['id'], 'nodeId' => $run['triggerNodeId'], 'sequence' => 1],
                json_decode($job['payload'], true)
            );
        }
    }

    /**
     * The same row dispatched again (as after a crash between commit and acknowledgement) starts no second run and
     * queues no second step: the run is unique on (workflowId, eventId, triggerNodeId).
     *
     * @return void
     */
    public function testTheSameRowDispatchedTwiceGivesOneRunPerTrigger()
    {
        $eventId = $this->outbox();
        $this->dispatcher()->dispatchBatch(100);
        $this->db->execute('UPDATE outbox SET "dispatchedAt" = NULL WHERE "eventId" = ?', [$eventId]);

        $this->dispatcher()->dispatchBatch(100);

        $this->assertNotNull($this->outboxRow($eventId)['dispatchedAt']);
        $runs = $this->runs();
        $this->assertCount(2, $runs);
        foreach ($runs as $run) {
            $this->assertCount(1, $this->jobs($run['id']));
        }
    }

    /**
     * A failure before the commit (here queuing the first step) rolls back the runs and leaves the row undispatched,
     * so the next wake-up dispatches it.
     *
     * @return void
     */
    public function testACrashBeforeCommitLeavesTheRowUndispatched()
    {
        $eventId = $this->outbox();
        $failing = new class ($this->db, new RuntimeConfig()) extends PostgresJobQueue {
            public function enqueue(NewJob $job): array
            {
                parent::enqueue($job);
                throw new \RuntimeException('worker died before the commit');
            }
        };

        $this->dispatcher($failing)->dispatchBatch(100);

        $this->assertNull($this->outboxRow($eventId)['dispatchedAt']);
        $this->assertSame([], $this->runs());
        $this->assertStringContainsString('worker died before the commit', (string) file_get_contents($this->logFile));

        $this->dispatcher()->dispatchBatch(100);

        $this->assertNotNull($this->outboxRow($eventId)['dispatchedAt']);
        $this->assertCount(2, $this->runs());
    }

    /**
     * A failing row does not use up the batch: the row behind it is still dispatched in the same call.
     *
     * @return void
     */
    public function testAFailingRowDoesNotKeepTheNextRowWaiting()
    {
        $first = $this->outbox();
        $second = $this->outbox();
        $failsOnce = new class ($this->db, new RuntimeConfig()) extends PostgresJobQueue {
            private $failed = false;

            public function enqueue(NewJob $job): array
            {
                if (!$this->failed) {
                    $this->failed = true;
                    throw new \RuntimeException('first row fails');
                }

                return parent::enqueue($job);
            }
        };

        $dispatched = $this->dispatcher($failsOnce)->dispatchBatch(1);

        $this->assertSame(1, $dispatched);
        $states = [$this->outboxRow($first)['dispatchedAt'] !== null, $this->outboxRow($second)['dispatchedAt'] !== null];
        sort($states);
        $this->assertSame([false, true], $states);
        $this->assertCount(2, $this->runs());
    }

    /**
     * LoopGuard reads the row's origin: a workflow whose own run caused the event is not started again and the
     * refusal is logged as the inline path does; the other workflow starts as a child of that run.
     *
     * @return void
     */
    public function testLoopGuardRefusesAWorkflowInItsOwnChainAndLogsIt()
    {
        list($workflowA, $workflowB) = array_keys($this->triggers);
        $parentRunId = (new EventRuns($this->db))->start([
            'workflowId' => $workflowA,
            'workflowVersion' => 7,
            'workflowVersionId' => $workflowA . '-v7',
            'triggerNodeId' => $this->triggers[$workflowA],
            'eventName' => 'issue.status.changed',
            'eventId' => create_guid(),
            'projectId' => $this->project,
            'depth' => 0,
            'inputs' => [],
        ]);
        $this->outbox(['type' => 'run', 'id' => $parentRunId, 'chain' => [], 'depth' => 1]);

        $this->dispatcher()->dispatchBatch(100);

        $children = array_values(array_filter($this->runs(), function ($run) use ($parentRunId) {
            return $run['parentRunId'] === $parentRunId;
        }));
        $this->assertCount(1, $children);
        $this->assertSame($workflowB, $children[0]['workflowId']);
        $this->assertSame(1, (int) $children[0]['depth']);
        $this->assertSame(
            ['id' => $parentRunId, 'chain' => [$parentRunId], 'workflowIds' => [$workflowA], 'depth' => 1],
            json_decode($children[0]['inputs'], true)[LoopGuard::KEY]
        );
        $this->assertStringContainsString(
            "Workflow {$workflowA} not started: workflow {$workflowA} changed this record itself.",
            (string) file_get_contents($this->logFile)
        );
    }

    /**
     * An event deeper than LoopGuard allows starts nothing, and the row is still dispatched.
     *
     * @return void
     */
    public function testLoopGuardRefusesAnEventNestedTooDeep()
    {
        $eventId = $this->outbox([
            'type' => 'run',
            'id' => create_guid(),
            'chain' => [],
            'depth' => LoopGuard::MAX_DEPTH + 1,
        ]);

        $this->dispatcher()->dispatchBatch(100);

        $this->assertNotNull($this->outboxRow($eventId)['dispatchedAt']);
        $this->assertSame([], $this->runs());
        $this->assertStringContainsString(
            'not started: runs nest deeper than ' . LoopGuard::MAX_DEPTH,
            (string) file_get_contents($this->logFile)
        );
    }

    /**
     * A row another dispatcher holds is passed over, not waited for.
     *
     * @return void
     */
    public function testARowAnotherDispatcherHoldsIsSkipped()
    {
        $eventId = $this->outbox();
        $this->other->begin();
        $this->other->fetchOne('SELECT id FROM outbox WHERE "eventId" = ? FOR UPDATE', Enum::FETCH_ASSOC, [$eventId]);

        $this->dispatcher()->dispatchBatch(100);
        $this->other->rollback();

        $this->assertNull($this->outboxRow($eventId)['dispatchedAt']);
        $this->assertSame([], $this->runs());
    }

    /**
     * @param PostgresJobQueue|null $jobs
     * @return OutboxDispatcher
     */
    private function dispatcher(?PostgresJobQueue $jobs = null): OutboxDispatcher
    {
        $adapter = new StreamAdapter($this->logFile);
        $adapter->setFormatter(new JsonLogFormatter(
            'gaia-cli',
            'application',
            new LogRedactor(SecureFieldCatalog::fromNames([])),
            new LogScope()
        ));
        $logger = new Logger('test', ['local' => $adapter]);
        $project = $this->project;
        $triggers = $this->triggers;
        $matcher = new class ($project, $triggers) extends TriggerMatcher {
            private $project;
            private $triggers;

            public function __construct($project, array $triggers)
            {
                $this->project = $project;
                $this->triggers = $triggers;
            }

            public function matches($eventName, $projectId)
            {
                if ($eventName !== 'issue.status.changed' || $projectId !== $this->project) {
                    return [];
                }
                $nodes = [];
                foreach ($this->triggers as $workflowId => $nodeId) {
                    $nodes[] = [
                        'workflowId' => $workflowId, 'nodeId' => $nodeId, 'config' => [], 'scope' => [],
                        'versionId' => $workflowId . '-v7', 'versionNumber' => 7,
                    ];
                }

                return $nodes;
            }
        };
        $graph = new class ($triggers) extends WorkflowGraphReader {
            private $triggers;

            public function __construct(array $triggers)
            {
                $this->triggers = $triggers;
            }

            public function workflow($workflowId)
            {
                if (!isset($this->triggers[$workflowId])) {
                    return null;
                }

                return [
                    'id' => $workflowId,
                    'name' => 'Dispatcher test',
                    'status' => WorkflowStatus::ACTIVE,
                    'version' => 7,
                    'ownerId' => null,
                    'createdUser' => '1',
                    'scope' => [],
                ];
            }
        };
        $jobs = $jobs ?? new PostgresJobQueue($this->db, new RuntimeConfig());

        return new OutboxDispatcher($this->db, new EventRunStarter($this->db, $jobs, $logger, $matcher, $graph), $logger);
    }

    /**
     * Append an issue.status.changed row for this test's project.
     *
     * @param array $origin
     * @return string The event id
     */
    private function outbox(array $origin = ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0]): string
    {
        $eventId = create_guid();
        $resourceId = create_guid();
        $this->db->execute(
            'INSERT INTO outbox (id, "eventId", "eventName", "workspaceId", "projectId", "resourceType", "resourceId",'
            . ' payload, origin, traceparent, "createdAt", "dispatchedAt")'
            . ' VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, NULL)',
            [
                create_guid(),
                $eventId,
                'issue.status.changed',
                $this->project,
                'Issue',
                $resourceId,
                json_encode([
                    'eventId' => $eventId,
                    'projectId' => $this->project,
                    'resource' => ['type' => 'Issue', 'id' => $resourceId],
                ]),
                json_encode($origin),
                self::TRACEPARENT,
                gmdate('Y-m-d H:i:s'),
            ]
        );

        return $eventId;
    }

    /**
     * @param string $eventId
     * @return array
     */
    private function outboxRow(string $eventId): array
    {
        return $this->db->fetchOne('SELECT * FROM outbox WHERE "eventId" = ?', Enum::FETCH_ASSOC, [$eventId]);
    }

    /**
     * The runs of this test's workflows started by an outbox event of its project.
     *
     * @return array[]
     */
    private function runs(): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM workflow_runs WHERE "workflowId" IN (?, ?) AND "eventId" IN'
            . ' (SELECT "eventId" FROM outbox WHERE "projectId" = ?) ORDER BY "workflowId"',
            Enum::FETCH_ASSOC,
            array_merge(array_keys($this->triggers), [$this->project])
        );
    }

    /**
     * @param string $runId
     * @return array[]
     */
    private function jobs(string $runId): array
    {
        return $this->db->fetchAll('SELECT * FROM jobs WHERE "runId" = ?', Enum::FETCH_ASSOC, [$runId]);
    }
}
