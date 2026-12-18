<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Tells the outside that the worker started a workflow run. The notice
 * carries ids only; the run itself is read from Gaia.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface WorkflowRunStarts
{
    /**
     * @param  array $run runId, workflowId, workflowVersionId, projectId, entityType, entityId.
     * @return bool False when the notice was due but not delivered; true when delivered or when the run has
     *              nothing to tell (no project).
     */
    public function started(array $run);
}
