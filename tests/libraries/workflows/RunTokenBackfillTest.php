<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\RunTokenBackfill;
use Phalcon\Db\Enum;
use PHPUnit\Framework\TestCase;
use function Gaia\Libraries\Utils\create_guid;

/**
 * RunTokenBackfill against the test database, inside a transaction rolled back after each test: every running or
 * waiting run gets exactly one token at its current node and the token's id on its steps, finished runs get none,
 * and running the backfill again changes nothing.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunTokenBackfillTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string
     */
    private $workflowId;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        $this->workflowId = create_guid();
        $this->db->begin();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        while ($this->db->isUnderTransaction()) {
            $this->db->rollback();
        }
    }

    /**
     * @return void
     */
    public function testAWaitingRunGetsOneWaitingTokenAtItsLatestStepAndItsStepsCarryIt()
    {
        $runId = $this->runRow('waiting');
        $first = $this->step($runId, 1, 'n-trigger', 'completed');
        $second = $this->step($runId, 2, 'n-ask', 'waiting');

        $this->assertContains($runId, (new RunTokenBackfill($this->db))->run());

        $tokens = $this->tokens($runId);
        $this->assertCount(1, $tokens);
        $this->assertSame('n-ask', $tokens[0]['nodeId']);
        $this->assertSame('waiting', $tokens[0]['status']);
        $this->assertNull($tokens[0]['parentTokenId']);
        $this->assertNull($tokens[0]['joinNodeId']);
        $this->assertSame($tokens[0]['id'], $this->stepToken($first));
        $this->assertSame($tokens[0]['id'], $this->stepToken($second));
    }

    /**
     * @return void
     */
    public function testARunningRunGetsAnActiveTokenAtTheNodeOfItsQueuedStepJob()
    {
        $runId = $this->runRow('running');
        $step = $this->step($runId, 1, 'n-trigger', 'completed');
        $this->stepJob($runId, 'n-next', 2);

        (new RunTokenBackfill($this->db))->run();

        $tokens = $this->tokens($runId);
        $this->assertCount(1, $tokens);
        $this->assertSame('n-next', $tokens[0]['nodeId']);
        $this->assertSame('active', $tokens[0]['status']);
        $this->assertSame($tokens[0]['id'], $this->stepToken($step));
    }

    /**
     * @return void
     */
    public function testARunningRunWithoutStepsOrJobsGetsATokenAtItsTriggerNode()
    {
        $runId = $this->runRow('running');

        (new RunTokenBackfill($this->db))->run();

        $tokens = $this->tokens($runId);
        $this->assertCount(1, $tokens);
        $this->assertSame('n-trigger', $tokens[0]['nodeId']);
    }

    /**
     * @return void
     */
    public function testFinishedRunsGetNoTokenAndTheirStepsStayAsTheyWere()
    {
        $steps = [];
        foreach (['completed', 'failed', 'cancelled'] as $status) {
            $runId = $this->runRow($status);
            $steps[] = $this->step($runId, 1, 'n-trigger', 'completed');
            (new RunTokenBackfill($this->db))->run();
            $this->assertSame([], $this->tokens($runId), $status);
        }
        foreach ($steps as $stepId) {
            $this->assertNull($this->stepToken($stepId));
        }
    }

    /**
     * @return void
     */
    public function testASecondRunChangesNothing()
    {
        $runId = $this->runRow('waiting');
        $step = $this->step($runId, 1, 'n-ask', 'waiting');
        $backfill = new RunTokenBackfill($this->db);
        $backfill->run();
        $token = $this->tokens($runId)[0]['id'];

        $this->assertNotContains($runId, $backfill->run());

        $tokens = $this->tokens($runId);
        $this->assertCount(1, $tokens);
        $this->assertSame($token, $tokens[0]['id']);
        $this->assertSame($token, $this->stepToken($step));
    }

    /**
     * @return void
     */
    public function testTheNewestLeasedOrQueuedStepJobOfTheRunWinsAndOtherJobsAreIgnored()
    {
        $runId = $this->runRow('running');
        $other = $this->runRow('completed');
        $this->step($runId, 1, 'n-trigger', 'completed');
        $this->stepJob($runId, 'n-old', 2, 'queued', 'workflow.step', '-2 hours');
        $this->stepJob($runId, 'n-leased', 3, 'leased', 'workflow.step', '-1 hour');
        $this->stepJob($runId, 'n-done', 4, 'succeeded', 'workflow.step', '+0 hours');
        $this->stepJob($runId, 'n-kind', 5, 'queued', 'other.kind', '+0 hours');
        $this->stepJob($other, 'n-other', 1, 'queued', 'workflow.step', '+1 hour');

        (new RunTokenBackfill($this->db))->run();

        $this->assertSame('n-leased', $this->tokens($runId)[0]['nodeId']);
    }

    /**
     * @return void
     */
    public function testAStepJobWhosePayloadIsNotJsonOrNamesNoNodeIsSkipped()
    {
        $runId = $this->runRow('running');
        $this->step($runId, 1, 'n-trigger', 'completed');
        $this->step($runId, 2, 'n-latest', 'completed');
        $this->stepJob($runId, 'n-good', 3, 'queued', 'workflow.step', '-1 hour');
        $this->stepJob($runId, null, 4, 'queued', 'workflow.step', '+0 hours', '{"nodeId":""}');
        $this->stepJob($runId, null, 5, 'queued', 'workflow.step', '+1 hour', 'not json {');
        $bare = $this->runRow('running');
        $this->step($bare, 1, 'n-latest', 'completed');
        $this->stepJob($bare, null, 2, 'queued', 'workflow.step', '+0 hours', 'not json {');

        (new RunTokenBackfill($this->db))->run();

        $this->assertSame('n-good', $this->tokens($runId)[0]['nodeId']);
        $this->assertSame('n-latest', $this->tokens($bare)[0]['nodeId']);
    }

    /**
     * @return void
     */
    public function testARunWithAnyTokenIsLeftAloneAndAStepThatHasATokenKeepsIt()
    {
        $runId = $this->runRow('running');
        $this->token($runId, 'done');
        $this->assertNotContains($runId, (new RunTokenBackfill($this->db))->run());
        $this->assertCount(1, $this->tokens($runId));

        $deletedOnly = $this->runRow('waiting');
        $this->token($deletedOnly, 'active', true);
        $kept = $this->step($deletedOnly, 1, 'n-ask', 'waiting');
        $this->db->execute('UPDATE workflow_run_steps SET "tokenId" = ? WHERE id = ?', ['t-earlier', $kept]);
        $fresh = $this->step($deletedOnly, 2, 'n-ask', 'waiting');

        $this->assertContains($deletedOnly, (new RunTokenBackfill($this->db))->run());

        $tokens = $this->tokens($deletedOnly);
        $this->assertCount(1, $tokens);
        $this->assertSame('t-earlier', $this->stepToken($kept));
        $this->assertSame($tokens[0]['id'], $this->stepToken($fresh));
    }

    /**
     * @param  string $runId
     * @param  string $status
     * @param  bool   $deleted
     * @return void
     */
    private function token(string $runId, string $status, bool $deleted = false): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO run_tokens (id, "runId", "nodeId", status, "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, \'n-trigger\', ?, ?, ?, ?)',
            [create_guid(), $runId, $status, $now, $now, $deleted ? 'true' : 'false']
        );
    }

    /**
     * @param  string $status
     * @return string
     */
    private function runRow(string $status): string
    {
        $runId = create_guid();
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "triggerNodeId", depth, status, inputs,'
            . ' "startedAt", "dateCreated", "dateModified", deleted) VALUES (?, ?, 1, \'n-trigger\', 0, ?, ?, ?, ?, ?, false)',
            [$runId, $this->workflowId, $status, '{}', $now, $now, $now]
        );

        return $runId;
    }

    /**
     * @param  string $runId
     * @param  int    $sequence
     * @param  string $nodeId
     * @param  string $status
     * @return string
     */
    private function step(string $runId, int $sequence, string $nodeId, string $status): string
    {
        $id = create_guid();
        $now = gmdate('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO workflow_run_steps (id, "runId", sequence, "nodeId", category, kind, status, "durationMs",'
            . ' "dateCreated", "dateModified", deleted) VALUES (?, ?, ?, ?, \'action\', \'test\', ?, 0, ?, ?, false)',
            [$id, $runId, $sequence, $nodeId, $status, $now, $now]
        );

        return $id;
    }

    /**
     * @param  string      $runId
     * @param  string|null $nodeId
     * @param  int         $sequence
     * @param  string      $status
     * @param  string      $kind
     * @param  string      $created Offset from now of the job's createdAt
     * @param  string|null $payload The raw payload, instead of one naming $nodeId
     * @return void
     */
    private function stepJob(
        string $runId,
        ?string $nodeId,
        int $sequence,
        string $status = 'queued',
        string $kind = 'workflow.step',
        string $created = '+0 hours',
        ?string $payload = null
    ): void {
        $this->db->execute(
            'INSERT INTO jobs (id, lane, kind, priority, status, "dueAt", attempts, "maxAttempts", "idempotencyKey",'
            . ' "runId", payload, "createdAt") VALUES (?, \'bulk\', ?, 100, ?,'
            . ' NOW() + INTERVAL \'1 day\', 0, 8, ?, ?, ?, ?)',
            [
                create_guid(),
                $kind,
                $status,
                $runId . ':' . $sequence,
                $runId,
                $payload ?? json_encode(['runId' => $runId, 'nodeId' => $nodeId, 'sequence' => $sequence]),
                gmdate('Y-m-d H:i:s', strtotime($created)),
            ]
        );
    }

    /**
     * @param  string $runId
     * @return array[]
     */
    private function tokens(string $runId): array
    {
        return $this->db->fetchAll(
            'SELECT id, "nodeId", status, "parentTokenId", "joinNodeId" FROM run_tokens WHERE "runId" = ?'
            . ' AND deleted = false ORDER BY id',
            Enum::FETCH_ASSOC,
            [$runId]
        );
    }

    /**
     * @param  string $stepId
     * @return string|null
     */
    private function stepToken(string $stepId): ?string
    {
        $row = $this->db->fetchOne(
            'SELECT "tokenId" FROM workflow_run_steps WHERE id = ?',
            Enum::FETCH_ASSOC,
            [$stepId]
        );

        return $row['tokenId'];
    }
}
