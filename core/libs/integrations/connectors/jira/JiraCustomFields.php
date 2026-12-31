<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Jira;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\CustomField;

/**
 * Lists the custom fields of a Jira site as the payload paths of the issue webhooks (Integrations D-029): one read of
 * GET /rest/api/3/field, keeping the fields marked custom. The path depends on the field's schema type, since Jira
 * nests an option's text under `value` and a user's name under `displayName`. Comment events carry no custom fields.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Jira
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JiraCustomFields
{
    private JiraApi $api;

    public function __construct(JiraApi $api)
    {
        $this->api = $api;
    }

    /**
     * @param ConnectorConnection $connection
     * @param string $eventType A Jira trigger
     * @return CustomField[] In the order Jira lists them; empty for events that carry no issue fields
     * @throws ConnectorError Jira's failure class when the read fails
     */
    public function fields(ConnectorConnection $connection, string $eventType): array
    {
        if ($eventType !== JiraWebhooks::EVENT_ISSUE_CREATED && $eventType !== JiraWebhooks::EVENT_ISSUE_UPDATED) {
            return [];
        }
        $response = $this->api->send('GET', '/rest/api/3/field', $connection);
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, 'Reading the Jira fields');
        }

        $fields = [];
        foreach ($response->body() as $field) {
            if (!is_array($field) || ($field['custom'] ?? false) !== true) {
                continue;
            }
            $id = (string) ($field['id'] ?? '');
            $title = trim((string) ($field['name'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $id) || $title === '' || isset($fields[$id])) {
                continue;
            }
            [$suffix, $type] = self::shape((string) ($field['schema']['type'] ?? ''), (string) ($field['schema']['custom'] ?? ''));
            $fields[$id] = new CustomField('issue.fields.' . $id . $suffix, $title, $type);
        }

        return array_values($fields);
    }

    /**
     * A select-type field arrives as an object ({self, value, id}): its schema.type starts with `option` (option,
     * option-with-child) or its schema.custom ends with :select, :radiobuttons or :cascadingselect, whatever the type.
     */
    private static function isOption(string $schemaType, string $customType): bool
    {
        if (strpos($schemaType, 'option') === 0) {
            return true;
        }
        foreach ([':select', ':radiobuttons', ':cascadingselect'] as $suffix) {
            if (substr($customType, -strlen($suffix)) === $suffix) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $schemaType Jira's schema.type of the field
     * @param string $customType Jira's schema.custom of the field
     * @return array{0: string, 1: string} The path suffix and the CustomField type
     */
    private static function shape(string $schemaType, string $customType): array
    {
        // A rich-text field (textarea) arrives as an Atlassian document, an object, not a string.
        if ($schemaType === 'string' && substr($customType, -9) === ':textarea') {
            return ['', 'any'];
        }
        if (self::isOption($schemaType, $customType)) {
            return ['.value', 'string'];
        }
        switch ($schemaType) {
            case 'user':
                return ['.displayName', 'string'];
            case 'array':
                return ['', 'array'];
            case 'number':
                return ['', 'number'];
            case 'string':
            case 'date':
            case 'datetime':
                return ['', 'string'];
            default:
                return ['', 'any'];
        }
    }
}
