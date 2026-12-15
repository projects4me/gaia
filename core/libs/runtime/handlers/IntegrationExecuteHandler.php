<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Execution\IntegrationExecuteJob;
use Gaia\Libraries\Integrations\Execution\IntegrationExecution;
use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Workflows\ConnectorStepResumer;

/**
 * Runs integration.execute jobs (Integrations D-006): one call of a connection's operation, recorded as a delivery,
 * through IntegrationExecution on the job's connection (the shared `db`). A connector_action step waiting on the call
 * is resumed through ConnectorStepResumer (Workflows D-015).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationExecuteHandler implements JobHandler
{
    /**
     * @var IntegrationExecution|null
     */
    private $execution;

    /**
     * @param IntegrationExecution|null $execution Injected in tests; built on the shared `db` when null
     */
    public function __construct(?IntegrationExecution $execution = null)
    {
        $this->execution = $execution;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return IntegrationExecuteJob::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $this->execution()->run($job, $context);
    }

    /**
     * @return IntegrationExecution
     */
    private function execution(): IntegrationExecution
    {
        if ($this->execution === null) {
            $this->execution = new IntegrationExecution(
                \Phalcon\Di\Di::getDefault()->getShared('db'),
                ConnectorRegistry::fromFile(),
                new ConnectorStepResumer()
            );
        }

        return $this->execution;
    }
}
