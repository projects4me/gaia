<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Integrations\Jobs\FieldListJob;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * Runs `integration.fields` jobs (Integrations D-029): each runs a stored custom field list through FieldListJob,
 * inside the job's transaction.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FieldListHandler implements JobHandler
{
    /**
     * @var FieldListJob|null Built on first use, on Gaia's shared `db`, which the job's transaction is on.
     */
    private $fieldLists;

    /**
     * @param FieldListJob|null $fieldLists
     */
    public function __construct(?FieldListJob $fieldLists = null)
    {
        $this->fieldLists = $fieldLists;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return FieldListJob::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $this->fieldLists()->run($job->payload(), $job->failedBefore(), $context);
    }

    /**
     * @return FieldListJob
     */
    private function fieldLists(): FieldListJob
    {
        if ($this->fieldLists === null) {
            $db = \Phalcon\Di\Di::getDefault()->getShared('db');
            $this->fieldLists = new FieldListJob($db, new PostgresJobQueue($db, RuntimeConfig::fromSettings()));
        }

        return $this->fieldLists;
    }
}
