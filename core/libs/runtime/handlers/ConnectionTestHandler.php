<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Integrations\Jobs\ConnectionTestJob;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * Runs `integration.test` jobs (Integrations D-004): each runs a stored connection test through ConnectionTestJob,
 * inside the job's transaction.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionTestHandler implements JobHandler
{
    /**
     * @var ConnectionTestJob|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $tests;

    /**
     * @param ConnectionTestJob|null $tests
     */
    public function __construct(?ConnectionTestJob $tests = null)
    {
        $this->tests = $tests;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return ConnectionTestJob::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $this->tests()->run($job->payload(), !$job->attemptsLeft());
    }

    /**
     * @return ConnectionTestJob
     */
    private function tests(): ConnectionTestJob
    {
        if ($this->tests === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->tests = new ConnectionTestJob($db, new PostgresJobQueue($db, RuntimeConfig::fromSettings()));
        }

        return $this->tests;
    }
}
