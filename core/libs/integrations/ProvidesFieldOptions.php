<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The optional part of the connector contract for remotes whose accepted values for an input field differ per site
 * (Integrations D-025), such as Jira's issue types of one project. An operation marks such a field in its input
 * schema with `x-options` (InputFieldOptions); ConnectorRegistry refuses a connector that marks one without
 * implementing this interface. The call fails with ConnectorErrors, like every connector call (D-001).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface ProvidesFieldOptions
{
    /**
     * The values the remote accepts for an operation's input field.
     *
     * @param ConnectorConnection $connection
     * @param string $operation The operation's name
     * @param string $field An input field the operation marks with x-options
     * @param array<string, mixed> $context The values of the fields the marker's dependsOn names, by field; a field
     *                                      without a value is left out
     * @return FieldOption[]
     * @throws ConnectorError When the remote refused or could not be reached
     */
    public function fieldOptions(ConnectorConnection $connection, string $operation, string $field, array $context): array;
}
