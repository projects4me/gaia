<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Checks a request for a trigger's custom fields (Integrations D-029) against the connector, without calling the
 * remote: the connection's connector must implement ProvidesCustomFields and declare a trigger for the event type.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FieldListRequest
{
    private ConnectorRegistry $registry;

    /**
     * @param ConnectorRegistry|null $registry The registry file when null.
     */
    public function __construct(?ConnectorRegistry $registry = null)
    {
        $this->registry = $registry ?? ConnectorRegistry::fromFile();
    }

    /**
     * @param  string $connectorKey
     * @param  string $connectorVersion
     * @param  string $eventType
     * @return string|null The problem to report on the request, or null when it is valid.
     * @throws ConnectorNotFound When the connector version is not registered.
     */
    public function problem($connectorKey, $connectorVersion, $eventType): ?string
    {
        if (!$this->registry->get($connectorKey, $connectorVersion) instanceof ProvidesCustomFields) {
            return 'The connector of this connection does not list custom fields.';
        }
        if ($this->registry->trigger($connectorKey, $connectorVersion, $eventType) === null) {
            return 'The connector of this connection declares no trigger for the event type ' . $eventType . '.';
        }

        return null;
    }
}
