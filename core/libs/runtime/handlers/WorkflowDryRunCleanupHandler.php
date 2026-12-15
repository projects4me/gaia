<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime\Handlers;

use Gaia\Libraries\Runtime\Job;
use Gaia\Libraries\Runtime\JobContext;
use Gaia\Libraries\Runtime\JobHandler;
use Gaia\Libraries\Workflows\WorkflowDryRunCleanup;

/**
 * Runs the workflowdryrun.cleanup job the system schedule of that name queues daily (Workflows D-014, Clock D-001).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime\Handlers
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowDryRunCleanupHandler implements JobHandler
{
    /**
     * @var WorkflowDryRunCleanup|null Built on first use.
     */
    private $cleanup;

    /**
     * @param WorkflowDryRunCleanup|null $cleanup
     */
    public function __construct(?WorkflowDryRunCleanup $cleanup = null)
    {
        $this->cleanup = $cleanup;
    }

    /**
     * {@inheritdoc}
     */
    public function kind(): string
    {
        return WorkflowDryRunCleanup::KIND;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Job $job, JobContext $context): void
    {
        $cleanup = $this->cleanup ?? new WorkflowDryRunCleanup(\Phalcon\Di\Di::getDefault()->getShared('db'));
        $removed = $cleanup->run(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $logger = $GLOBALS['logger'] ?? null;
        if ($logger instanceof \Phalcon\Logger\LoggerInterface) {
            $logger->info(WorkflowDryRunCleanup::KIND, ['removed' => $removed]);
        }
    }
}
