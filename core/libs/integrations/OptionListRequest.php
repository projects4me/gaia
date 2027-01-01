<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * Checks a request for a field's choices (Integrations D-026) against the connector's declaration, without calling the
 * remote: the connection's connector must declare the operation, the field must carry `x-options`, and the context may
 * only hold the fields that marker's `dependsOn` names. It may leave any of them out, even all (an empty context, as
 * the editor sends for a trigger's payload field, D-030): the connector decides what it lists without them.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OptionListRequest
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
     * @param  string $operation
     * @param  string $field
     * @param  mixed  $context The decoded context: a list of field values by name
     * @return string|null The problem to report on the request, or null when it is valid.
     */
    public function problem($connectorKey, $connectorVersion, $operation, $field, $context): ?string
    {
        try {
            $descriptor = $this->registry->operation($connectorKey, $connectorVersion, $operation);
        } catch (ConnectorNotFound $unknown) {
            return 'The connector of this connection does not declare the operation ' . $operation . '.';
        }
        $optionFields = $descriptor->optionFields();
        if (!array_key_exists($field, $optionFields)) {
            return 'The field ' . $field . ' of the operation ' . $operation . ' does not list choices (no x-options).';
        }
        if (!is_array($context) || ($context !== [] && array_is_list($context))) {
            return 'context must be an object of the values of the fields the choices depend on.';
        }
        $outside = array_values(array_diff(array_keys($context), $optionFields[$field]));
        if ($outside !== []) {
            return 'context holds fields the choices do not depend on: ' . implode(', ', $outside) . '.';
        }

        return null;
    }
}
