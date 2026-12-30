<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The optional part of the connector contract for remotes whose webhook payloads carry fields that differ per site
 * (Integrations D-029), such as Jira's custom fields. A trigger's payload schema is static, so it cannot name them; a
 * connector implementing this lists them per connection and event type, for the workflow editor's field pickers. The
 * call fails with ConnectorErrors, like every connector call (D-001).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface ProvidesCustomFields
{
    /**
     * The site-specific fields a trigger's payload carries on this connection.
     *
     * @param ConnectorConnection $connection
     * @param string $eventType A trigger the connector declares
     * @return CustomField[]
     * @throws ConnectorError When the remote refused or could not be reached
     */
    public function customFields(ConnectorConnection $connection, string $eventType): array;
}
