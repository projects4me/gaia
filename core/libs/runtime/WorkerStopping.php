<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * Thrown into a running handler when the worker was told to stop and the shutdown grace period ran out (Runtime
 * D-004). It is not a job failure: the worker rolls the handler's writes back and gives the job back to the queue.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkerStopping extends \RuntimeException
{
    /**
     * @param int $graceSeconds
     */
    public function __construct(int $graceSeconds)
    {
        parent::__construct("The worker is stopping and the job did not finish within the {$graceSeconds} s grace period.");
    }
}
