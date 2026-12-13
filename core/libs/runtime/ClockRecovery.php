<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * Work a worker takes on again on each clock tick, after the lease reap (for
 * example the workflow runs stuck in running, Runtime D-008). The worker only
 * logs what was taken on, so it knows nothing of the domain behind it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface ClockRecovery
{
    /**
     * Takes the stuck work on again, committing its own transaction.
     *
     * @return array[] What was taken on: each with an id and a status (how it was taken on); none when another worker
     *                 holds the recovery.
     * @throws \LogicException When a transaction is open on the connection.
     */
    public function recover();
}
