<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Gaia\Libraries\Integrations\Execution\ExecuteResult;
use Gaia\Libraries\Integrations\Execution\ExecuteStepResumer;

/**
 * Resumes a connector_action step with its integration.execute job's result (Workflows D-015, Integrations D-006), by
 * queueing a workflow.resume job in the execute job's transaction (QueuedStepResumer): by `done` with the operation's
 * output, by the business outcome's port with its output, or with the failure's class, which the resume routes
 * through the step's error ports. A runtime class the step has no port for (rate limited) counts as retryable.
 *
 * A step that no longer waits is left alone by the resume job, and a second resume of the same step while the first
 * is queued queues nothing (both are keyed by the step id), so a replayed execute job does not move the run twice.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorStepResumer implements ExecuteStepResumer
{
    /**
     * @var QueuedStepResumer
     */
    private $resumer;

    /**
     * @param QueuedStepResumer|null $resumer
     */
    public function __construct(?QueuedStepResumer $resumer = null)
    {
        $this->resumer = $resumer ?: new QueuedStepResumer();
    }

    /**
     * {@inheritdoc}
     */
    public function resume(string $stepId, ExecuteResult $result): void
    {
        if ($result->isFailure()) {
            $class = (string) $result->errorClass();
            $this->resumer->fail(
                $stepId,
                in_array($class, ErrorPorts::CLASSES, true) ? $class : ErrorPorts::RETRYABLE,
                (string) $result->error(),
                $result->durationMs()
            );

            return;
        }
        $port = $result->kind() === ExecuteResult::BUSINESS_OUTCOME
            ? (string) $result->businessOutcome()
            : ConnectorAction::DONE;
        $this->resumer->resume($stepId, $port, $result->output(), $result->durationMs());
    }
}
