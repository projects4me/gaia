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
use Gaia\Libraries\Workflows\CascadeLimits;
use Gaia\Libraries\Workflows\LoopGuard;
use Gaia\Libraries\Workflows\RunStartNotices;
use Gaia\Libraries\Workflows\TriggerMatcher;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowRunStarts;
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
     * @var array[] workflowId => allowWorkflowTriggers and selfTriggerLimit, the cascade settings the stub graph
     *              reports; a workflow not listed allows triggers from workflows with limit 0
     */
    private $cascade = [];

    /**
     * @var array[] The runs the dispatcher announced as started, in order.
     */
    private $announced = [];

    /**
     * @var bool Whether announcing a start throws.
     */
    private $announceFails = false;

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
            $this->assertSame(self::TRACEPARENT, $run['traceparent'], 'the run keeps its trigger trace');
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
            // The first step advances the run's first token, opened at the trigger node (Workflows D-004).
            $token = $this->db->fetchOne(
                'SELECT id, "nodeId", status FROM run_tokens WHERE "runId" = ?',
                \Phalcon\Db\Enum::FETCH_ASSOC,
                [$run['id']]
            );
            $this->assertSame([$run['triggerNodeId'], 'active'], [$token['nodeId'], $token['status']]);
            $this->assertSame(
                ['runId' => $run['id'], 'tokenId' => $token['id'], 'nodeId' => $run['triggerNodeId'], 'sequence' => 1],
                json_decode($job['payload'], true)
            );
            $this->assertSame('run:' . $run['id'], $job['concurrencyKey']);
            $this->assertSame(1, (int) $run['lastSequence']);
        }
    }

    /**
     * Integrations D-002: an integration flow's run reads the event's integration view as `resource` and
     * `changes`, without the full record; a business workflow's run reads today's payload, without the view.
     *
     * @return void
     */
    public function testAnIntegrationFlowReadsTheIntegrationViewAndABusinessWorkflowTodaysPayload()
    {
        [$integrationFlow, $business] = array_keys($this->triggers);
        $this->cascade[$integrationFlow] = ['allowWorkflowTriggers' => true, 'selfTriggerLimit' => 0, 'kind' => 'integration_flow'];
        $this->cascade[$business] = ['allowWorkflowTriggers' => true, 'selfTriggerLimit' => 0, 'kind' => 'business'];
        $view = [
            'resource' => ['schemaVersion' => 1, 'id' => 'i-1', 'subject' => 'Ship it'],
            'changes' => ['status' => ['before' => 'open', 'after' => 'done']],
        ];
        $eventId = $this->outbox(['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0], [
            'occurredAt' => '2026-12-15T10:00:00Z',
            'actor' => ['id' => '1', 'name' => 'Admin'],
            'issue' => ['id' => 'i-1', 'subject' => 'Ship it', 'newColumn' => 'not for integrations'],
            'changes' => ['status' => ['before' => 'open', 'after' => 'done'], 'newColumn' => ['before' => null, 'after' => 'x']],
            'integration' => $view,
        ]);

        $this->dispatcher()->dispatchBatch(100);

        $inputs = [];
        foreach ($this->runs() as $run) {
            $inputs[$run['workflowId']] = json_decode($run['inputs'], true);
        }
        $this->assertSame(
            ['actor', 'changes', 'eventId', 'eventName', 'occurredAt', 'projectId', 'resource'],
            $this->sortedKeys($inputs[$integrationFlow])
        );
        $this->assertSame($view['resource'], $inputs[$integrationFlow]['resource']);
        $this->assertSame($view['changes'], $inputs[$integrationFlow]['changes']);
        $this->assertSame($eventId, $inputs[$integrationFlow]['eventId']);
        $this->assertArrayNotHasKey('integration', $inputs[$business]);
        $this->assertSame('not for integrations', $inputs[$business]['issue']['newColumn']);
        $this->assertSame(['type' => 'Issue'], array_intersect_key($inputs[$business]['resource'], ['type' => true]));
    }

    /**
     * @param array $values
     * @return string[]
     */
    private function sortedKeys(array $values): array
    {
        $keys = array_keys($values);
        sort($keys);

        return $keys;
    }

    /**
     * Acceptance: once the row commits, each run it started is announced once (workflow.run.started) with its
     * workflow, version, project and the record the event is about.
     *
     * @return void
     */
    public function testEachStartedRunIsAnnouncedWithTheRecordItIsAbout()
    {
        $eventId = $this->outbox();
        $resourceId = json_decode($this->outboxRow($eventId)['payload'], true)['resource']['id'];

        $this->dispatcher()->dispatchBatch(100);

        $runs = $this->runs();
        $this->assertCount(2, $this->announced);
        $byRun = [];
        foreach ($this->announced as $run) {
            $byRun[$run['runId']] = $run;
        }
        foreach ($runs as $run) {
            $this->assertSame([
                'runId' => $run['id'],
                'workflowId' => $run['workflowId'],
                'workflowVersionId' => $run['workflowId'] . '-v7',
                'projectId' => $this->project,
                'entityType' => 'Issue',
                'entityId' => $resourceId,
            ], $byRun[$run['id']] ?? null);
        }
    }

    /**
     * A row dispatched again starts no run, so it announces none; a row rolled back announces nothing.
     *
     * @return void
     */
    public function testOnlyCommittedNewRunsAreAnnounced()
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
        $this->assertSame([], $this->announced);

        $this->dispatcher()->dispatchBatch(100);
        $this->assertCount(2, $this->announced);

        $this->db->execute('UPDATE outbox SET "dispatchedAt" = NULL WHERE "eventId" = ?', [$eventId]);
        $this->dispatcher()->dispatchBatch(100);
        $this->assertCount(2, $this->announced);
    }

    /**
     * Announcing fails open: the row stays dispatched, its runs stay started and the failure is logged.
     *
     * @return void
     */
    public function testAFailedAnnouncementLeavesTheRowDispatched()
    {
        $eventId = $this->outbox();
        $this->announceFails = true;

        $this->assertSame(1, $this->dispatcher()->dispatchBatch(100));

        $this->assertNotNull($this->outboxRow($eventId)['dispatchedAt']);
        $this->assertCount(2, $this->runs());
        $log = (string) file_get_contents($this->logFile);
        // The first failure skips the row's other notice: a dead receiver costs one attempt per row.
        $this->assertSame(1, substr_count($log, 'workflow run start not announced'));
        $this->assertStringContainsString('"skipped":1', $log);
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
     * LoopGuard reads the row's origin: a workflow whose own run caused the event is not started again (its
     * self-trigger limit is 0) and the refusal is logged as one structured line; the other workflow starts as a child
     * of that run, in its chain. A run no run caused is the root of its own chain.
     *
     * @return void
     */
    public function testLoopGuardRefusesAWorkflowInItsOwnChainAndLogsIt()
    {
        list($workflowA, $workflowB) = array_keys($this->triggers);
        $parentRunId = $this->parentRun($workflowA);
        $this->outbox(['type' => 'run', 'id' => $parentRunId, 'chain' => [], 'depth' => 1]);

        $this->dispatcher()->dispatchBatch(100);

        $parent = $this->runRow($parentRunId);
        $this->assertSame($parentRunId, $parent['chain']);
        $children = $this->children($parentRunId);
        $this->assertCount(1, $children);
        $this->assertSame($workflowB, $children[0]['workflowId']);
        $this->assertSame(1, (int) $children[0]['depth']);
        $this->assertSame($parentRunId, $children[0]['chain']);
        $this->assertSame(
            ['id' => $parentRunId, 'chain' => [$parentRunId], 'workflowIds' => [$workflowA], 'depth' => 1],
            json_decode($children[0]['inputs'], true)[LoopGuard::KEY]
        );
        $this->assertSame(
            [['reason' => LoopGuard::SELF_TRIGGER, 'workflowId' => $workflowA, 'chain' => $parentRunId]],
            $this->refusals()
        );
    }

    /**
     * A grandchild run stays in the root's chain, and a workflow already in it starts again only up to its
     * self-trigger limit: once in the chain with limit 1 it starts, twice it is refused.
     *
     * @return void
     */
    public function testASelfTriggerLimitLetsAWorkflowStartAgainThatOftenInItsChain()
    {
        list($workflowA, $workflowB) = array_keys($this->triggers);
        $this->cascade[$workflowA] = ['allowWorkflowTriggers' => true, 'selfTriggerLimit' => 1];
        $this->cascade[$workflowB] = ['allowWorkflowTriggers' => false, 'selfTriggerLimit' => 0];
        $rootRunId = $this->parentRun($workflowA);
        $this->outbox(['type' => 'run', 'id' => $rootRunId, 'chain' => [], 'depth' => 1]);

        $this->dispatcher()->dispatchBatch(100);

        $children = $this->children($rootRunId);
        $this->assertCount(1, $children);
        $this->assertSame($workflowA, $children[0]['workflowId']);
        $this->assertSame($rootRunId, $children[0]['chain']);

        $childRunId = $children[0]['id'];
        $this->outbox(['type' => 'run', 'id' => $childRunId, 'chain' => [$rootRunId], 'depth' => 2]);
        $this->dispatcher()->dispatchBatch(100);

        $this->assertSame([], $this->children($childRunId));
        $reasons = array_column($this->refusals(), 'reason', 'workflowId');
        $this->assertSame(LoopGuard::SELF_TRIGGER, $reasons[$workflowA]);
        $this->assertSame(LoopGuard::CASCADE_DISABLED, $reasons[$workflowB]);
        $this->assertSame([$rootRunId], array_values(array_unique(array_column($this->refusals(), 'chain'))));
    }

    /**
     * A workflow that does not allow triggers from workflows is not started by a run's change, but a person's change
     * still starts it.
     *
     * @return void
     */
    public function testAWorkflowThatDoesNotAllowTriggersFromWorkflowsStartsOnlyForPeople()
    {
        list($workflowA, $workflowB) = array_keys($this->triggers);
        $this->cascade[$workflowB] = ['allowWorkflowTriggers' => false, 'selfTriggerLimit' => 3];
        $parentRunId = $this->parentRun($workflowA);
        $this->outbox(['type' => 'run', 'id' => $parentRunId, 'chain' => [], 'depth' => 1]);
        $this->dispatcher()->dispatchBatch(100);

        $this->assertSame([], $this->children($parentRunId));
        $this->assertContains(
            ['reason' => LoopGuard::CASCADE_DISABLED, 'workflowId' => $workflowB, 'chain' => $parentRunId],
            $this->refusals()
        );

        $eventId = $this->outbox();
        $this->dispatcher()->dispatchBatch(100);
        $byPerson = array_filter($this->runs(), function ($run) use ($eventId) {
            return $run['eventId'] === $eventId;
        });
        $this->assertSame([$workflowA, $workflowB], array_values(array_column($byPerson, 'workflowId')));
        foreach ($byPerson as $run) {
            $this->assertSame($run['id'], $run['chain']);
        }
    }

    /**
     * An event deeper than the configured depth starts nothing, and the row is still dispatched; at the configured
     * depth it starts.
     *
     * @return void
     */
    public function testLoopGuardRefusesAnEventNestedTooDeep()
    {
        $max = CascadeLimits::maxDepth();
        $rootRunId = create_guid();
        $eventId = $this->outbox(['type' => 'run', 'id' => $rootRunId, 'chain' => [], 'depth' => $max + 1]);

        $this->dispatcher()->dispatchBatch(100);

        $this->assertNotNull($this->outboxRow($eventId)['dispatchedAt']);
        $this->assertSame([], $this->runs());
        $this->assertSame(
            [LoopGuard::DEPTH],
            array_values(array_unique(array_column($this->refusals(), 'reason')))
        );
        $this->assertSame([$rootRunId], array_values(array_unique(array_column($this->refusals(), 'chain'))));

        $this->outbox(['type' => 'run', 'id' => $rootRunId, 'chain' => [], 'depth' => $max]);
        $this->dispatcher()->dispatchBatch(100);
        $this->assertCount(2, $this->runs());
    }

    /**
     * A chain that already created its budget of runs within the window refuses the next one (reason chain_budget);
     * once the chain's runs are older than the window it starts again.
     *
     * @return void
     */
    public function testAChainOverItsBudgetIsRefusedUntilTheWindowPasses()
    {
        $rootRunId = create_guid();
        $budget = CascadeLimits::chainBudget();
        $now = gmdate('Y-m-d H:i:s');
        for ($i = 0; $i < $budget; $i++) {
            $this->db->execute(
                'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "workflowVersionId", "triggerNodeId",'
                . ' "eventId", chain, depth, status, inputs, "startedAt", "dateCreated", "dateModified", deleted)'
                . ' VALUES (?, ?, 1, ?, ?, ?, ?, 1, \'completed\', \'{}\', ?, ?, ?, false)',
                [create_guid(), create_guid(), create_guid(), 'trigger', create_guid(), $rootRunId, $now, $now, $now]
            );
        }
        $this->outbox(['type' => 'run', 'id' => $rootRunId, 'chain' => [], 'depth' => 1]);

        $this->dispatcher()->dispatchBatch(100);

        $this->assertSame([], $this->runs());
        $this->assertContains(LoopGuard::CHAIN_BUDGET, array_column($this->refusals(), 'reason'));

        $old = gmdate('Y-m-d H:i:s', time() - (CascadeLimits::chainWindowMinutes() + 1) * 60);
        $this->db->execute('UPDATE workflow_runs SET "dateCreated" = ? WHERE chain = ?', [$old, $rootRunId]);
        $this->outbox(['type' => 'run', 'id' => $rootRunId, 'chain' => [], 'depth' => 1]);
        $this->dispatcher()->dispatchBatch(100);

        $this->assertNotSame([], $this->runs());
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
        $graph = new class ($triggers, $this->cascade) extends WorkflowGraphReader {
            private $triggers;
            private $cascade;

            public function __construct(array $triggers, array $cascade)
            {
                $this->triggers = $triggers;
                $this->cascade = $cascade;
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
                ] + ($this->cascade[$workflowId] ?? ['allowWorkflowTriggers' => true, 'selfTriggerLimit' => 0]);
            }
        };
        $jobs = $jobs ?? new PostgresJobQueue($this->db, new RuntimeConfig());

        $starts = new class ($this->announced, $this->announceFails) implements WorkflowRunStarts {
            private $announced;
            private $fails;

            public function __construct(array &$announced, &$fails)
            {
                $this->announced = &$announced;
                $this->fails = &$fails;
            }

            public function started(array $run)
            {
                if ($this->fails) {
                    throw new \RuntimeException('Hermes is down');
                }
                $this->announced[] = $run;
                return true;
            }
        };

        return new OutboxDispatcher(
            $this->db,
            new EventRunStarter($this->db, $jobs, $logger, $matcher, $graph),
            $logger,
            new RunStartNotices($starts, $logger)
        );
    }

    /**
     * Append an issue.status.changed row for this test's project.
     *
     * @param array $origin
     * @param array $extra  Further payload keys.
     * @return string The event id
     */
    private function outbox(
        array $origin = ['type' => 'person', 'id' => '1', 'chain' => [], 'depth' => 0],
        array $extra = []
    ): string {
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
                ] + $extra),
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
     * A run of the workflow no run caused, as the dispatcher records it.
     *
     * @param string $workflowId
     * @return string The run id
     */
    private function parentRun(string $workflowId): string
    {
        return (new EventRuns($this->db))->start([
            'workflowId' => $workflowId,
            'workflowVersion' => 7,
            'workflowVersionId' => $workflowId . '-v7',
            'triggerNodeId' => $this->triggers[$workflowId],
            'eventName' => 'issue.status.changed',
            'eventId' => create_guid(),
            'projectId' => $this->project,
            'depth' => 0,
            'inputs' => [],
        ]);
    }

    /**
     * @param string $runId
     * @return array
     */
    private function runRow(string $runId): array
    {
        return $this->db->fetchOne('SELECT * FROM workflow_runs WHERE id = ?', Enum::FETCH_ASSOC, [$runId]);
    }

    /**
     * @param string $parentRunId
     * @return array[]
     */
    private function children(string $parentRunId): array
    {
        return array_values(array_filter($this->runs(), function ($run) use ($parentRunId) {
            return $run['parentRunId'] === $parentRunId;
        }));
    }

    /**
     * The refusals logged so far: reason, workflowId and chain of each `workflow run refused` line.
     *
     * @return array[]
     */
    private function refusals(): array
    {
        $refusals = [];
        foreach (file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry) && ($entry['msg'] ?? null) === 'workflow run refused') {
                $refusals[] = ['reason' => $entry['reason'], 'workflowId' => $entry['workflowId'], 'chain' => $entry['chain']];
            }
        }

        return $refusals;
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
