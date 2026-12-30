<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Jobs;

use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\CustomField;
use Gaia\Libraries\Integrations\ProvidesCustomFields;

/**
 * The `integration.fields` job (Integrations D-029): a trigger's custom fields are never fetched in the request. It
 * fills a stored Integrationfieldlist through ConnectorListJob, keyed by `fields:<connectionId>`: it calls the
 * connector's `customFields` with the row's event type and stores `done` with the fields (at most MAX_FIELDS, the first
 * of each path, `truncated` set when the remote listed more).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Jobs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FieldListJob extends ConnectorListJob
{
    public const KIND = 'integration.fields';

    /**
     * The most fields stored for one list.
     */
    public const MAX_FIELDS = 300;

    /**
     * The concurrency key prefix of field jobs; config/runtime.php caps it.
     */
    public const CONCURRENCY_PREFIX = 'fields:';

    /**
     * {@inheritdoc}
     */
    protected function kind(): string
    {
        return self::KIND;
    }

    /**
     * {@inheritdoc}
     */
    protected function concurrencyPrefix(): string
    {
        return self::CONCURRENCY_PREFIX;
    }

    /**
     * {@inheritdoc}
     */
    protected function table(): string
    {
        return 'integration_field_lists';
    }

    /**
     * {@inheritdoc}
     */
    protected function requestColumns(): array
    {
        return ['eventType'];
    }

    /**
     * {@inheritdoc}
     */
    protected function fetch(Connector $connector, ConnectorConnection $connection, array $list)
    {
        if (!$connector instanceof ProvidesCustomFields) {
            throw new CapabilityMissing('The connector of this connection does not list custom fields.');
        }
        $fields = [];
        foreach ($connector->customFields($connection, (string) $list['eventType']) as $field) {
            if (!$field instanceof CustomField) {
                throw new \UnexpectedValueException('customFields must return CustomField objects.');
            }
            $fields[$field->path()] ??= $field->toArray();
        }

        return [
            'fields' => json_encode(array_slice(array_values($fields), 0, self::MAX_FIELDS), JSON_INVALID_UTF8_SUBSTITUTE),
            'truncated' => count($fields) > self::MAX_FIELDS ? 'true' : 'false',
        ];
    }
}
