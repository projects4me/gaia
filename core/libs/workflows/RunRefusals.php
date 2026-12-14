<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The errors a run in flight is failed with when its next step cannot be read: the step job, the resume job and the
 * stuck-run recovery fail it the same way.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RunRefusals
{
    /**
     * The run has no Workflowversion to take its steps from (PP-015). The version backfill pins every run that was
     * in flight when versions came in, so this only shows a run written outside the dispatcher.
     */
    public const NOT_PINNED = 'The run is not pinned to a workflow version, so it has no graph to run.';

    /**
     * The run's workflow was deleted: there is no one left to act as.
     */
    public const WORKFLOW_GONE = 'The workflow no longer exists.';

    private function __construct()
    {
    }
}
