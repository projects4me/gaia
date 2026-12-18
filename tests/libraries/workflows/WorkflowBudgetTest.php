<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Limits\LimitScope;
use Gaia\Libraries\Workflows\WorkflowBudget;
use PHPUnit\Framework\TestCase;

/**
 * The runs-per-hour and processing-time budgets of a workflow (Limits D-003).
 */
class WorkflowBudgetTest extends TestCase
{
    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string[]
     */
    private $workflows = [];

    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->getShared('db');
        $this->workflows = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->workflows as $workflowId) {
            $this->db->execute(
                'DELETE FROM workflow_run_steps WHERE "runId" IN (SELECT id FROM workflow_runs WHERE "workflowId" = ?)',
                [$workflowId]
            );
            $this->db->execute('DELETE FROM workflow_runs WHERE "workflowId" = ?', [$workflowId]);
        }
    }

    public function testThe1001stStartInAnHourIsRefusedWhileAnotherWorkflowStarts()
    {
        $busy = $this->workflow();
        $quiet = $this->workflow();
        $this->runs($busy, 1000, gmdate('Y-m-d H:i:s', time() - 60));

        $budget = new WorkflowBudget($this->db);
        $this->assertSame(WorkflowBudget::RUNS, $budget->refusal($busy, LimitScope::system()));
        $this->assertNull($budget->refusal($quiet, LimitScope::system()));
    }

    public function testTheLastStartWithinTheLimitIsAllowed()
    {
        $id = $this->workflow();
        $this->runs($id, 999, gmdate('Y-m-d H:i:s', time() - 60));

        $this->assertNull((new WorkflowBudget($this->db))->refusal($id, LimitScope::system()));
    }

    public function testRunsOlderThanAnHourDoNotCount()
    {
        $id = $this->workflow();
        $this->runs($id, 1000, gmdate('Y-m-d H:i:s', time() - 7200));

        $this->assertNull((new WorkflowBudget($this->db))->refusal($id, LimitScope::system()));
    }

    public function testAWorkflowOverTheProcessingTimeIsRefusedUntilOldStepsLeaveTheWindow()
    {
        $id = $this->workflow();
        $runs = $this->runs($id, 1, gmdate('Y-m-d H:i:s', time() - 60));
        $step = $this->step($runs[0], 3600000, gmdate('Y-m-d H:i:s', time() - 43000));
        $budget = new WorkflowBudget($this->db);

        $this->assertSame(WorkflowBudget::TIME, $budget->refusal($id, LimitScope::system()));

        $this->db->execute('UPDATE workflow_run_steps SET "finishedAt" = ? WHERE id = ?', [
            gmdate('Y-m-d H:i:s', time() - 44000), $step,
        ]);
        $this->assertNull($budget->refusal($id, LimitScope::system()));
    }

    public function testAPerWorkflowOverrideRaisesTheBudgets()
    {
        $id = $this->workflow();
        $runs = $this->runs($id, 1000, gmdate('Y-m-d H:i:s', time() - 60));
        $this->step($runs[0], 3600000, gmdate('Y-m-d H:i:s', time() - 60));
        $budget = new WorkflowBudget($this->db);
        $this->assertNotNull($budget->refusal($id, LimitScope::system()));

        $raised = LimitScope::system()->withWorkflow([
            'workflow.runsPerHour' => 2000,
            'workflow.processingMinutesPer12h' => 120,
        ]);
        $this->assertNull($budget->refusal($id, $raised));
    }

    private function workflow(): string
    {
        return $this->workflows[] = 'wb-' . substr(md5(uniqid('', true)), 0, 20);
    }

    /**
     * @return string[] the run ids
     */
    private function runs(string $workflowId, int $count, string $created): array
    {
        $this->db->execute(
            'INSERT INTO workflow_runs (id, "workflowId", "workflowVersion", "triggerNodeId", depth, status, inputs,'
            . ' "dateCreated", "dateModified", deleted)'
            . ' SELECT \'wbr-\' || md5(? || g::text), ?, 1, \'trigger\', 0, \'completed\', \'{}\', ?, ?, false'
            . ' FROM generate_series(1, ?) g',
            [$workflowId, $workflowId, $created, $created, $count]
        );
        $rows = $this->db->fetchAll('SELECT id FROM workflow_runs WHERE "workflowId" = ?', \Phalcon\Db\Enum::FETCH_ASSOC, [$workflowId]);

        return array_column($rows, 'id');
    }

    private function step(string $runId, int $durationMs, string $finishedAt): string
    {
        $id = 'wbs-' . substr(md5(uniqid('', true)), 0, 20);
        $this->db->execute(
            'INSERT INTO workflow_run_steps (id, "runId", "nodeId", sequence, kind, category, status, "durationMs",'
            . ' "finishedAt", "dateCreated", "dateModified", deleted)'
            . ' VALUES (?, ?, \'n\', 1, \'action\', \'action\', \'completed\', ?, ?, ?, ?, false)',
            [$id, $runId, $durationMs, $finishedAt, $finishedAt, $finishedAt]
        );

        return $id;
    }
}
