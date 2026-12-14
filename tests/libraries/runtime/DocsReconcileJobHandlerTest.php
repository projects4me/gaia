<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Runtime;

use Gaia\Libraries\Docs\DocsReconcileHandler;
use Gaia\Libraries\Runtime\Handlers\DocsReconcileJobHandler;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandlers;
use Gaia\Libraries\Runtime\JobQueue;
use PHPUnit\Framework\TestCase;

/**
 * Tests the docs.reconcile job handler (Clock D-001): it is found by kind and runs the docs reconcile within a deadline
 * inside the job's time budget.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocsReconcileJobHandlerTest extends TestCase
{
    /**
     * @return void
     */
    public function testTheWorkerFindsItByKind()
    {
        $handler = JobHandlers::discover()->forKind('docs.reconcile');

        $this->assertInstanceOf(DocsReconcileJobHandler::class, $handler);
    }

    /**
     * @return void
     */
    public function testItRunsTheReconcileWithADeadlineAfterNow()
    {
        $reconcile = $this->createMock(DocsReconcileHandler::class);
        $reconcile->expects($this->once())->method('run')->willReturnCallback(
            function (\DateTimeImmutable $slot, \DateTimeImmutable $deadline) {
                $this->assertGreaterThan($slot, $deadline);

                return ['thinned' => 0, 'orphanStates' => 0];
            }
        );
        $job = new Job(['id' => 'job-1', 'lane' => 'bulk', 'kind' => 'docs.reconcile', 'attempt' => 1, 'payload' => '{}']);

        (new DocsReconcileJobHandler($reconcile))->handle($job, new JobContext($this->createMock(JobQueue::class), 'job-1', 'w'));
    }
}
