<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookJobs;
use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Phalcon\Events\Event;

/**
 * Queues the remote side of an Integrationwebhook save in its transaction (Runtime D-001, Integrations D-017): a new
 * webhook's `integration.webhook.register` job, and a deleted (now `removing`) webhook's `integration.webhook.remove`
 * job, so the row and its job commit together or not at all.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RemoteWebhookQueueComponent
{
    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The new Integrationwebhook, inside the save's transaction.
     * @return void
     */
    public function afterCreateInTransaction(Event $event, $controller, $model)
    {
        $this->jobs($model)->register((string) $model->id, (string) $model->connectionId, (string) $model->workspaceId);
    }

    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The deleted Integrationwebhook, inside the delete's transaction.
     * @return void
     */
    public function afterDeleteInTransaction(Event $event, $controller, $model)
    {
        $this->jobs($model)->remove((string) $model->id, (string) $model->connectionId, (string) $model->workspaceId);
    }

    /**
     * @param  mixed $model
     * @return RemoteWebhookJobs
     */
    private function jobs($model): RemoteWebhookJobs
    {
        return new RemoteWebhookJobs(new PostgresJobQueue($model->getWriteConnection(), RuntimeConfig::fromSettings()));
    }
}
