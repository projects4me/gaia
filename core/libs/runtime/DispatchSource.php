<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * Rows the dispatcher lane turns into runs (Runtime D-005): the outbox (OutboxDispatcher) and the integration inbox
 * (InboxDispatcher, Workflows D-016). Each row is dispatched in a transaction of its own.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface DispatchSource
{
    /**
     * Dispatches up to a batch of rows, each in its own transaction; rows that fail are left for the next call.
     *
     * @param  int $batch
     * @return int The number of rows dispatched
     */
    public function dispatchBatch(int $batch): int;
}
