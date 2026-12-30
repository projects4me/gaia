<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Integrations\Jobs\OptionListJob;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * Runs `integration.options` jobs (Integrations D-026): each runs a stored option list through OptionListJob,
 * inside the job's transaction.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OptionListHandler implements JobHandler
{
    /**
     * @var OptionListJob|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $lists;

    /**
     * @param OptionListJob|null $lists
     */
    public function __construct(?OptionListJob $lists = null)
    {
        $this->lists = $lists;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return OptionListJob::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $this->lists()->run($job->payload(), $job->failedBefore(), $context);
    }

    /**
     * @return OptionListJob
     */
    private function lists(): OptionListJob
    {
        if ($this->lists === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->lists = new OptionListJob($db, new PostgresJobQueue($db, RuntimeConfig::fromSettings()));
        }

        return $this->lists;
    }
}
