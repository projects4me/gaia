<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Libraries\Serviceusers\ConnectionServiceUser;
use Phalcon\Events\Event;

/**
 * Creates or renames a connection's service user when the connection is saved (Integrations D-004). It listens to the
 * 'InTransaction' events RestController fires inside the save's transaction, so the user commits with the connection
 * or rolls back with it. integrationconnectionBehavior has already set the connection's serviceUserId.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationServiceUserComponent
{
    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The saved Integrationconnection, inside the save's transaction.
     * @return void
     */
    public function afterCreateInTransaction(Event $event, $controller, $model)
    {
        $this->provision($model);
    }

    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The saved Integrationconnection, inside the save's transaction.
     * @return void
     */
    public function afterUpdateInTransaction(Event $event, $controller, $model)
    {
        $this->provision($model);
    }

    /**
     * @param  mixed $model
     * @return void
     */
    private function provision($model): void
    {
        (new ConnectionServiceUser())->provision((string) $model->serviceUserId, (string) $model->name);
    }
}
