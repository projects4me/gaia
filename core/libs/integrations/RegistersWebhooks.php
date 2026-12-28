<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The optional part of the connector contract for remotes whose webhooks can only be created through their API
 * (Integrations D-016, D-017). A connector that implements it can have Integrationwebhook rows on its connections:
 * the `integration.webhook.register` job calls registerWebhook and the `integration.webhook.remove` job calls
 * removeWebhook. A connector without it refuses those rows (422). Both calls fail with ConnectorErrors, like every
 * connector call (D-001); a removeWebhook answered 404 counts as removed.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface RegistersWebhooks
{
    /**
     * Create a webhook on the remote that posts what happens to `scope` to `callbackUrl`.
     *
     * @param ConnectorConnection $connection
     * @param string $scope The id of the remote object the webhook watches
     * @param string $callbackUrl The connection's hook URL, with its secret (D-007)
     * @return RemoteWebhook The webhook the remote created
     * @throws ConnectorError When the remote refused or could not be reached
     */
    public function registerWebhook(ConnectorConnection $connection, string $scope, string $callbackUrl): RemoteWebhook;

    /**
     * Delete a webhook registerWebhook created.
     *
     * @param ConnectorConnection $connection
     * @param string $remoteWebhookId RemoteWebhook::id() of the registration
     * @return void
     * @throws ConnectorError When the remote refused or could not be reached; a 404 means it is already gone
     */
    public function removeWebhook(ConnectorConnection $connection, string $remoteWebhookId): void;
}
