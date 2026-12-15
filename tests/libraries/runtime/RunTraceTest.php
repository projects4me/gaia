<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Workflows\EventRuns;
use Gaia\Libraries\Workflows\RunTrace;
use PHPUnit\Framework\TestCase;

use function Gaia\Libraries\Utils\create_guid;

/**
 * Tests for the trace a run belongs to: which traceparents are stored, and which one a job of the run carries.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunTraceTest extends TestCase
{
    private const RUN_TRACE = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';
    private const OTHER_TRACE = '00-11111111111111111111111111111111-2222222222222222-01';

    /**
     * @var \Phalcon\Db\Adapter\AdapterInterface
     */
    private $db;

    /**
     * @var string
     */
    private $workflow;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->db = \Phalcon\Di\Di::getDefault()->get('db');
        $this->workflow = 'rt-wf-' . substr(md5(uniqid('', true)), 0, 12);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->db->execute('DELETE FROM workflow_runs WHERE "workflowId" = ?', [$this->workflow]);
        $this->db->close();
    }

    /**
     * Only a valid traceparent that fits the column is kept; anything else is null, so a bad value never fails a run.
     *
     * @return void
     */
    public function testNormalizeKeepsOnlyAValidTraceparent()
    {
        $this->assertSame(self::RUN_TRACE, RunTrace::normalize('  ' . self::RUN_TRACE . ' '));
        $this->assertNull(RunTrace::normalize(null));
        $this->assertNull(RunTrace::normalize(''));
        $this->assertNull(RunTrace::normalize('not-a-traceparent'));
        $this->assertNull(RunTrace::normalize(self::RUN_TRACE . '-vendor-extension'), 'longer than the column');
        $this->assertNull(RunTrace::normalize(['00']));
    }

    /**
     * The run's own traceparent wins over the one given; a run without one, or no run, takes the given one.
     *
     * @return void
     */
    public function testARunsJobsCarryItsTraceparent()
    {
        $withTrace = $this->startRun(self::RUN_TRACE, 'a');
        $withoutTrace = $this->startRun(null, 'b');

        $this->assertSame(self::RUN_TRACE, RunTrace::of($withTrace, self::OTHER_TRACE));
        $this->assertSame(self::OTHER_TRACE, RunTrace::of($withoutTrace, self::OTHER_TRACE), 'a run from before');
        $this->assertNull(RunTrace::of($withoutTrace, ''));
        $this->assertSame(self::OTHER_TRACE, RunTrace::of(null, self::OTHER_TRACE));
        $this->assertSame(self::OTHER_TRACE, RunTrace::of('', self::OTHER_TRACE));
    }

    /**
     * An invalid traceparent on a started run is stored as null, and the run still starts.
     *
     * @return void
     */
    public function testARunWithABadTraceparentStillStarts()
    {
        $runId = $this->startRun('x' . str_repeat('y', 80), 'c');

        $this->assertNotNull($runId);
        $this->assertNull(RunTrace::of($runId, null));
    }

    /**
     * @param  string|null $traceparent
     * @param  string      $suffix
     * @return string|null
     */
    private function startRun($traceparent, string $suffix)
    {
        return (new EventRuns($this->db))->start([
            'workflowId' => $this->workflow,
            'workflowVersion' => 1,
            'workflowVersionId' => $this->workflow . '-v1',
            'triggerNodeId' => 'node-' . $suffix,
            'eventName' => 'issue.status.changed',
            'eventId' => create_guid(),
            'entityType' => 'Issue',
            'entityId' => create_guid(),
            'projectId' => 'rt-project',
            'parentRunId' => null,
            'depth' => 0,
            'inputs' => [],
            'traceparent' => $traceparent,
        ]);
    }
}
