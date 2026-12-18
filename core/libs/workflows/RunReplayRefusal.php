<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * A replay of a run that is refused: the run is not found (404), or it cannot be replayed on the workflow as it is now
 * (422): it is still open, a sub-process called it, the workflow is not Active or has no published version, its
 * trigger is gone or changed, its project left the workflow's scope, or a budget is used. The code is the HTTP status.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RunReplayRefusal extends \RuntimeException
{
}
