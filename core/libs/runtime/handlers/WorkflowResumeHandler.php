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
use Gaia\Libraries\Workflows\WorkflowResumeJob;
use Gaia\MVC\REST\Controllers\Components\Events\AgentRunLiveEvents;
use Gaia\MVC\REST\Controllers\Components\Events\WorkflowRunLiveEvents;

/**
 * Runs `workflow.resume` jobs (Runtime D-008): each answers a waiting actor
 * step and takes its run on through WorkflowResumeJob inside the job's
 * transaction. Once the job commits it tells workflow.run.finished through
 * RunNotices when the answer ended the run, over Hermes with HermesPublisher's
 * timeout and fail-open rule.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowResumeHandler implements JobHandler
{
    /**
     * @var WorkflowResumeJob|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $resumes;

    /**
     * @var RunNotices|null Built on first use.
     */
    private $notices;

    /**
     * @param WorkflowResumeJob|null $resumes
     * @param RunNotices|null      $notices
     */
    public function __construct(?WorkflowResumeJob $resumes = null, ?RunNotices $notices = null)
    {
        $this->resumes = $resumes;
        $this->notices = $notices;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return WorkflowResumeJob::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $taken = $this->resumes()->take($job->payload(), $job->traceparent());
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
     * @return WorkflowResumeJob
     */
    private function resumes(): WorkflowResumeJob
    {
        if ($this->resumes === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->resumes = new WorkflowResumeJob($db, new PostgresJobQueue($db, RuntimeConfig::fromSettings()));
        }

        return $this->resumes;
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
