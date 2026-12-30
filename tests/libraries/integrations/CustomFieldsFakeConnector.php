<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\CustomField;
use Gaia\Libraries\Integrations\ProvidesCustomFields;

/**
 * The fake connector that lists its triggers' custom fields (ProvidesCustomFields, Integrations D-029), under the key
 * `fake-fields`: one string field per event type.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CustomFieldsFakeConnector extends FakeConnector implements ProvidesCustomFields
{
    public const KEY = 'fake-fields';

    /**
     * {@inheritdoc}
     */
    public function customFields(ConnectorConnection $connection, string $eventType): array
    {
        return [new CustomField('fields.customfield_1.value', 'Application (' . $eventType . ')', 'string')];
    }
}
