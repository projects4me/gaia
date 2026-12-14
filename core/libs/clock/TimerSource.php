<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Queues the timers some waiting work should have and may not (work that started waiting before its timers were
 * queued, e.g. at deploy). ScheduleSync runs each source when a worker starts, in a transaction of its own; queueing
 * must be idempotent (timers keyed by idempotency keys), since every worker start runs it again.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface TimerSource
{
    /**
     * @param  AdapterInterface $db The connection of the open transaction to read and queue on
     * @return void
     */
    public function queueMissing(AdapterInterface $db): void;
}
