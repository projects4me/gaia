<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Phalcon\Db\Adapter\AdapterInterface;

/**
 * Wakes the worker's dispatcher lane: sends the `dispatcher` notification on the jobs channel, so a worker that
 * listens runs its dispatch sources (outbox, inbox) at once instead of on its next clock tick. Postgres delivers a
 * NOTIFY sent inside a transaction only when that transaction commits.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DispatcherWake
{
    /**
     * @param  AdapterInterface $db The connection the new work was written on.
     * @return void
     */
    public function notify(AdapterInterface $db): void
    {
        $db->execute('NOTIFY ' . OutboxWriter::CHANNEL . ", '" . OutboxWriter::DISPATCHER . "'");
    }
}
