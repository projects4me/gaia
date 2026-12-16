<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * A bulk job was refused because the queue holds as many jobs as the ceiling allows (Reliability §4.3, Runtime D-014).
 * The work waits upstream: the caller keeps its cursor and tries again at its next tick.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class QueueCeilingReached extends \RuntimeException
{
}
