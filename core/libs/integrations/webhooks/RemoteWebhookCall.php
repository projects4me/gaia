<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Webhooks;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\Execution\DeliveryText;
use Gaia\Libraries\Integrations\RegistersWebhooks;

/**
 * What a register or remove job calls its webhook's remote with (Integrations D-017): the connection's connector, its
 * opened connection, and the masking of its secret values for whatever the remote answered.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Webhooks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RemoteWebhookCall
{
    private RegistersWebhooks $connector;
    private ConnectorConnection $connection;
    private DeliveryText $text;

    /**
     * @param RegistersWebhooks $connector
     * @param ConnectorConnection $connection
     * @param DeliveryText $text Masks the connection's secret values
     */
    public function __construct(RegistersWebhooks $connector, ConnectorConnection $connection, DeliveryText $text)
    {
        $this->connector = $connector;
        $this->connection = $connection;
        $this->text = $text;
    }

    public function connector(): RegistersWebhooks
    {
        return $this->connector;
    }

    public function connection(): ConnectorConnection
    {
        return $this->connection;
    }

    public function text(): DeliveryText
    {
        return $this->text;
    }
}
