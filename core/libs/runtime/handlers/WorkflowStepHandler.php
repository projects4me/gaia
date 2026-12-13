<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\RunNotices;
use Gaia\Libraries\Workflows\WorkflowStepJob;
use Gaia\MVC\REST\Controllers\Components\Events\AgentRunLiveEvents;
use Gaia\MVC\REST\Controllers\Components\Events\WorkflowChangeOutbox;
use Gaia\MVC\REST\Controllers\Components\Events\WorkflowRunLiveEvents;

/**
 * Runs `workflow.step` jobs (PP-003, Runtime D-007): each takes one step of a
 * durable run through WorkflowStepJob inside the job's transaction. Once the
 * job commits it tells the outside where the run stands through RunNotices:
 * the agents' runtimes about a 'Run agent' step the run now waits for, and
 * workflow.run.finished when the run completed or failed, both over Hermes
 * with HermesPublisher's timeout and fail-open rule.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowStepHandler implements JobHandler
{
    /**
     * @var WorkflowStepJob|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $steps;

    /**
     * @var RunNotices|null Built on first use.
     */
    private $notices;

    /**
     * @param WorkflowStepJob|null $steps
     * @param RunNotices|null      $notices
     */
    public function __construct(?WorkflowStepJob $steps = null, ?RunNotices $notices = null)
    {
        $this->steps = $steps;
        $this->notices = $notices;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return WorkflowStepJob::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        // Between two steps is the safe point: a job of a cancelled run takes no step (the locked run check in
        // WorkflowStepJob covers a cancel that lands while this job waits for the run's lock).
        if ($context->cancelled()) {
            return;
        }
        $taken = $this->steps()->take($job->payload(), $job->traceparent());
        if ($taken === null) {
            return;
        }
        list($run, $status) = $taken;
        $notices = $this->notices();
        $context->afterCommit(function () use ($notices, $run, $status) {
            $notices->told($run, $status);
        });
    }

    /**
     * @return WorkflowStepJob
     */
    private function steps(): WorkflowStepJob
    {
        if ($this->steps === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->steps = new WorkflowStepJob(
                $db,
                new PostgresJobQueue($db, RuntimeConfig::fromSettings()),
                null,
                null,
                null,
                new WorkflowChangeOutbox()
            );
        }

        return $this->steps;
    }

    /**
     * @return RunNotices
     */
    private function notices(): RunNotices
    {
        if ($this->notices === null) {
            $this->notices = new RunNotices(new AgentRunLiveEvents(), new WorkflowRunLiveEvents());
        }

        return $this->notices;
    }
}
