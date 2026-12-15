<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;

/**
 * Workflowdryrun Controller: start (create) and read dry runs of a workflow (Workflows D-014). A dry run is queued as
 * a `workflow.dryrun` job in the save's transaction; the trace is read back with GET.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowdryrunController extends RestController
{
    /**
     * The components this controller uses.
     *
     * @var array
     */
    public $uses = array('WorkflowDryRunQueue');
}
