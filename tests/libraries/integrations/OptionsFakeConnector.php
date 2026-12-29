<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\FieldOption;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\ProvidesFieldOptions;
use Gaia\Libraries\Workflows\SideEffectClass;

/**
 * The fake connector that lists a field's choices (ProvidesFieldOptions, Integrations D-025), under the key
 * `fake-options`. On top of the fake's operations it declares `file_item`, whose `project` input lists its choices
 * and whose `type` input lists them by project.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OptionsFakeConnector extends FakeConnector implements ProvidesFieldOptions
{
    public const KEY = 'fake-options';

    /**
     * The input schema of file_item.
     *
     * @return array
     */
    public static function fileItemInput(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'project' => [
                    'type' => 'string',
                    'title' => 'Project',
                    'description' => 'The project the item is filed in.',
                    'x-options' => ['dependsOn' => []],
                ],
                'type' => [
                    'type' => 'string',
                    'title' => 'Item type',
                    'x-options' => ['dependsOn' => ['project']],
                ],
                'name' => ['type' => 'string'],
            ],
            'required' => ['project', 'type', 'name'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function operations(): array
    {
        $item = ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']];

        return array_merge(parent::operations(), [
            new OperationDescriptor('file_item', self::fileItemInput(), $item, SideEffectClass::EXTERNAL_WRITE),
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function fieldOptions(ConnectorConnection $connection, string $operation, string $field, array $context): array
    {
        return [new FieldOption($field . '-1', ucfirst($field) . ' one')];
    }
}
