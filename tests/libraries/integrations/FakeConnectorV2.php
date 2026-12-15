<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Workflows\SideEffectClass;

/**
 * Version 2 of the fake connector: version 1's operations plus `delete_item`, so tests can tell versions apart.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FakeConnectorV2 extends FakeConnector
{
    public const VERSION = '2';

    /**
     * {@inheritdoc}
     */
    public function operations(): array
    {
        $operations = parent::operations();
        $operations[] = new OperationDescriptor(
            'delete_item',
            ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']],
            ['type' => 'object'],
            SideEffectClass::EXTERNAL_WRITE,
            [],
            true
        );

        return $operations;
    }
}
