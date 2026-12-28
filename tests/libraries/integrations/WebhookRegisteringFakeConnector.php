<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\RegistersWebhooks;
use Gaia\Libraries\Integrations\RemoteWebhook;

/**
 * The fake connector with webhooks registered through its API (RegistersWebhooks, Integrations D-017), under the key
 * `fake-hooks`. Each call is recorded in $calls; a test sets $failure to make the next calls throw it. The remote id
 * is `hook-<scope>`; the error message repeats the connection's token, so tests can check it is masked.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WebhookRegisteringFakeConnector extends FakeConnector implements RegistersWebhooks
{
    public const KEY = 'fake-hooks';

    /**
     * @var array[] Each call as [method, ...arguments]
     */
    public static array $calls = [];

    /**
     * @var ConnectorError|null What the next calls throw
     */
    public static ?ConnectorError $failure = null;

    /**
     * {@inheritdoc}
     */
    public function registerWebhook(ConnectorConnection $connection, string $scope, string $callbackUrl): RemoteWebhook
    {
        self::$calls[] = ['registerWebhook', $scope, $callbackUrl];
        $this->failIfAsked($connection);

        return new RemoteWebhook('hook-' . $scope);
    }

    /**
     * {@inheritdoc}
     */
    public function removeWebhook(ConnectorConnection $connection, string $remoteWebhookId): void
    {
        self::$calls[] = ['removeWebhook', $remoteWebhookId];
        $this->failIfAsked($connection);
    }

    private function failIfAsked(ConnectorConnection $connection): void
    {
        if (self::$failure !== null) {
            throw self::$failure->withMessage(self::$failure->getMessage() . ' (token ' . $connection->secret('token') . ')');
        }
    }
}
