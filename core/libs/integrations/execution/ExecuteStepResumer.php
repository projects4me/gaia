<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

/**
 * Resumes the workflow step that waits on an integration.execute job with the job's final result (Integrations
 * D-006). The connector_action node provides the implementation; the integrations package only calls it, so it does
 * not depend on the workflow engine's run classes (Workflows D-015: ConnectorStepResumer). It still uses the shared
 * workflow error types (StepTimeoutError) to tell a timed-out call apart.
 *
 * A result that the call returned is given inside the job's transaction, so the resume commits with the job's success.
 * A failure is given after the dead attempt was rolled back and recorded, in a transaction of its own.
 * An implementation must ignore a step that is no longer waiting: an operator replay of a dead job can resume the
 * same step again, and a failure resume that could not be written (it fails open) leaves the step waiting.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface ExecuteStepResumer
{
    /**
     * @param string $stepId The waiting step
     * @param ExecuteResult $result
     * @return void
     */
    public function resume(string $stepId, ExecuteResult $result): void;
}
