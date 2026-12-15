<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Libraries\Integrations\Jobs\ConnectionTestJob;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Events\Event;

/**
 * Queues the `integration.test` job of a new connection test in the transaction that saves it (Runtime D-001,
 * Integrations D-005), so the row and its job commit together or not at all.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectionTestQueueComponent
{
    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The new Integrationconnectiontest, inside the save's transaction.
     * @return void
     */
    public function afterCreateInTransaction(Event $event, $controller, $model)
    {
        $queue = new PostgresJobQueue($model->getWriteConnection(), RuntimeConfig::fromSettings());
        (new ConnectionTestJob($model->getWriteConnection(), $queue))->queue((string) $model->id, (string) $model->connectionId);
    }
}
