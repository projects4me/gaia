<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Jobs;

use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\FieldOption;
use Gaia\Libraries\Integrations\ProvidesFieldOptions;

/**
 * The `integration.options` job (Integrations D-026): a field's choices are never fetched in the request. It fills a
 * stored Integrationoptionlist through ConnectorListJob, keyed by `options:<connectionId>`: it calls the connector's
 * `fieldOptions` with the row's operation, field and context, and stores `done` with the options (at most MAX_OPTIONS,
 * `truncated` set when the remote listed more).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Jobs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OptionListJob extends ConnectorListJob
{
    public const KIND = 'integration.options';

    /**
     * The most options stored for one list.
     */
    public const MAX_OPTIONS = 500;

    /**
     * The concurrency key prefix of option jobs; config/runtime.php caps it.
     */
    public const CONCURRENCY_PREFIX = 'options:';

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
        return 'integration_option_lists';
    }

    /**
     * {@inheritdoc}
     */
    protected function requestColumns(): array
    {
        return ['operation', 'field', 'context'];
    }

    /**
     * {@inheritdoc}
     */
    protected function fetch(Connector $connector, ConnectorConnection $connection, array $list)
    {
        if (!$connector instanceof ProvidesFieldOptions) {
            throw new CapabilityMissing('The connector of this connection does not list field choices.');
        }
        $context = json_decode((string) $list['context'], true);
        $options = $connector->fieldOptions($connection, $list['operation'], $list['field'], is_array($context) ? $context : []);
        $stored = array_map(
            static fn (FieldOption $option) => ['value' => $option->value(), 'label' => $option->label()],
            array_slice(array_values($options), 0, self::MAX_OPTIONS)
        );

        return [
            'options' => json_encode($stored, JSON_INVALID_UTF8_SUBSTITUTE),
            'truncated' => count($options) > self::MAX_OPTIONS ? 'true' : 'false',
        ];
    }
}
