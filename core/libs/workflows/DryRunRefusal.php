<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * A dry run that cannot start (no such workflow, version or trigger, a sample the workflow would not run for), or a
 * node a dry run refuses to take because it cannot keep it free of side effects (WorkflowDryRun). The code is the
 * HTTP status a request that asked for the dry run is answered with.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DryRunRefusal extends \RuntimeException
{
}
