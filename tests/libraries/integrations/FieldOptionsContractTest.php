<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorCatalog;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\FieldOption;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Workflows\SideEffectClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the optional field-choices contract (Integrations D-025): the x-options marker read by
 * OperationDescriptor and each marker it refuses, ConnectorRegistry refusing a marker on a connector without
 * ProvidesFieldOptions, the FieldOption value object, and the connector catalog passing the marker through.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FieldOptionsContractTest extends TestCase
{
    /**
     * @param array $properties
     * @return OperationDescriptor
     */
    private function operation(array $properties): OperationDescriptor
    {
        return new OperationDescriptor('file_item', ['type' => 'object', 'properties' => $properties], [], SideEffectClass::EXTERNAL_READ);
    }

    /**
     * A valid marker names its field and what it depends on; an operation without one has no option fields.
     *
     * @return void
     */
    public function testReadsAValidMarker()
    {
        $operation = new OperationDescriptor('file_item', OptionsFakeConnector::fileItemInput(), [], SideEffectClass::EXTERNAL_WRITE);

        $this->assertSame(['project' => [], 'type' => ['project']], $operation->optionFields());
        $this->assertSame([], $this->operation(['name' => ['type' => 'string']])->optionFields());
        $this->assertSame(['type' => []], $this->operation(['type' => ['type' => 'string', 'x-options' => []]])->optionFields());
    }

    /**
     * A marker that is not valid is refused when the operation is built.
     *
     * @dataProvider invalidMarkers
     * @param array $properties
     * @param string $message
     * @return void
     */
    public function testRefusesAnInvalidMarker(array $properties, string $message)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->operation($properties);
    }

    /**
     * @return array[]
     */
    public static function invalidMarkers(): array
    {
        $project = ['type' => 'string'];

        return [
            'a marker on an integer property' => [
                ['count' => ['type' => 'integer', 'x-options' => []]],
                'input count: x-options is only allowed on a string property',
            ],
            'a marker on a property without a type' => [
                ['count' => ['x-options' => []]],
                'only allowed on a string property',
            ],
            'dependsOn naming an unknown property' => [
                ['project' => $project, 'type' => ['type' => 'string', 'x-options' => ['dependsOn' => ['board']]]],
                "names 'board', which is not another input property",
            ],
            'dependsOn naming its own field' => [
                ['type' => ['type' => 'string', 'x-options' => ['dependsOn' => ['type']]]],
                "names 'type', which is not another input property",
            ],
            'dependsOn that is not a list' => [
                ['project' => $project, 'type' => ['type' => 'string', 'x-options' => ['dependsOn' => 'project']]],
                'dependsOn must be a list of input names',
            ],
            'dependsOn with an empty name' => [
                ['project' => $project, 'type' => ['type' => 'string', 'x-options' => ['dependsOn' => ['']]]],
                'must be non-empty strings',
            ],
            'a marker with another key' => [
                ['type' => ['type' => 'string', 'x-options' => ['source' => 'remote']]],
                'x-options must be an object with only dependsOn',
            ],
            'a marker that is not an object' => [
                ['type' => ['type' => 'string', 'x-options' => true]],
                'x-options must be an object with only dependsOn',
            ],
            'dependsOn that is an object' => [
                ['project' => $project, 'type' => ['type' => 'string', 'x-options' => ['dependsOn' => ['a' => 'project']]]],
                'dependsOn must be a list of input names',
            ],
            'dependsOn naming a field twice' => [
                ['project' => $project, 'type' => ['type' => 'string', 'x-options' => ['dependsOn' => ['project', 'project']]]],
                'dependsOn names a field twice',
            ],
            'two fields depending on each other' => [
                [
                    'project' => ['type' => 'string', 'x-options' => ['dependsOn' => ['type']]],
                    'type' => ['type' => 'string', 'x-options' => ['dependsOn' => ['project']]],
                ],
                'dependsOn forms a cycle (project -> type -> project)',
            ],
            'a longer cycle' => [
                [
                    'a' => ['type' => 'string', 'x-options' => ['dependsOn' => ['b']]],
                    'b' => ['type' => 'string', 'x-options' => ['dependsOn' => ['c']]],
                    'c' => ['type' => 'string', 'x-options' => ['dependsOn' => ['a']]],
                ],
                'dependsOn forms a cycle (a -> b -> c -> a)',
            ],
        ];
    }

    /**
     * A connector that implements ProvidesFieldOptions resolves with its marked fields.
     *
     * @return void
     */
    public function testTheRegistryResolvesAMarkerWithTheInterface()
    {
        $registry = new ConnectorRegistry([OptionsFakeConnector::KEY => ['1' => OptionsFakeConnector::class]]);

        $this->assertSame(['project' => [], 'type' => ['project']], $registry->operation(OptionsFakeConnector::KEY, '1', 'file_item')->optionFields());
    }

    /**
     * A connector that marks an input field without implementing ProvidesFieldOptions is refused when resolved.
     *
     * @return void
     */
    public function testTheRegistryRefusesAMarkerWithoutTheInterface()
    {
        $connector = new class extends FakeConnector {
            public function operations(): array
            {
                return array_merge(parent::operations(), [
                    new OperationDescriptor('file_item', OptionsFakeConnector::fileItemInput(), [], SideEffectClass::EXTERNAL_WRITE),
                ]);
            }
        };
        $registry = new ConnectorRegistry(['fake' => ['1' => get_class($connector)]]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('operation file_item marks input fields with x-options, so the connector must implement ProvidesFieldOptions');
        $registry->get('fake');
    }

    /**
     * The connector catalog returns the input schema with its marker, title and description as declared.
     *
     * @return void
     */
    public function testTheCatalogPassesTheMarkerThrough()
    {
        $catalog = new ConnectorCatalog(new ConnectorRegistry([OptionsFakeConnector::KEY => ['1' => OptionsFakeConnector::class]]));
        $operations = array_column($catalog->all()[0]['operations'], null, 'name');

        $this->assertSame(OptionsFakeConnector::fileItemInput(), $operations['file_item']['inputSchema']);
        $this->assertSame(['dependsOn' => ['project']], $operations['file_item']['inputSchema']['properties']['type']['x-options']);
    }

    /**
     * A field option holds a non-empty value, without surrounding whitespace, and a non-empty label.
     *
     * @return void
     */
    public function testAFieldOptionNeedsAValueAndLabel()
    {
        $option = new FieldOption('10001', 'Bug');
        $this->assertSame(['10001', 'Bug'], [$option->value(), $option->label()]);

        foreach ([['', 'Bug'], ['10001', ' ']] as list($value, $label)) {
            try {
                new FieldOption($value, $label);
                $this->fail("{$value}/{$label} was accepted.");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('non-empty value and label', $e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not have surrounding whitespace');
        new FieldOption("10001\n", 'Bug');
    }

    /**
     * The fake connector's choices come back as field options.
     *
     * @return void
     */
    public function testTheFakeConnectorListsChoices()
    {
        $options = (new OptionsFakeConnector())->fieldOptions(new ConnectorConnection('connection-1'), 'file_item', 'type', ['project' => 'p-1']);

        $this->assertSame([['type-1', 'Type one']], array_map(fn(FieldOption $o) => [$o->value(), $o->label()], $options));
    }
}
