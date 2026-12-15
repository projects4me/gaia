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
use Gaia\Libraries\Workflows\WorkflowDryRunJob;

/**
 * Runs `workflow.dryrun` jobs (Workflows D-014): each walks a stored dry run's workflow and stores the trace, through
 * WorkflowDryRunJob, inside the job's transaction.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowDryRunHandler implements JobHandler
{
    /**
     * @var WorkflowDryRunJob|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $dryRuns;

    /**
     * @param WorkflowDryRunJob|null $dryRuns
     */
    public function __construct(?WorkflowDryRunJob $dryRuns = null)
    {
        $this->dryRuns = $dryRuns;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return WorkflowDryRunJob::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $this->dryRuns()->run($job->payload());
    }

    /**
     * @return WorkflowDryRunJob
     */
    private function dryRuns(): WorkflowDryRunJob
    {
        if ($this->dryRuns === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->dryRuns = new WorkflowDryRunJob($db, new PostgresJobQueue($db, RuntimeConfig::fromSettings()));
        }

        return $this->dryRuns;
    }
}
