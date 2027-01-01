<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorCatalog;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\TriggerDescriptor;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the x-options marker on a trigger's payload fields (Integrations D-030): the marker read by
 * PayloadFieldOptions when the descriptor is built, ConnectorRegistry refusing one that names an operation or input
 * that does not list choices, and the connector catalog passing it through.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class PayloadFieldOptionsTest extends TestCase
{
    /**
     * @var TriggerDescriptor|null The trigger the registry test's connector adds
     */
    public static $trigger;

    /**
     * @param array $name The schema of the payload field item.type.name
     * @return array A payload schema with the field nested two levels down
     */
    private static function payload(array $name): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'item' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'type' => ['type' => ['object', 'null'], 'properties' => ['name' => $name]],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param string $operation
     * @param string $field
     * @return array A string property marked with the operation input
     */
    private static function marked(string $operation, string $field): array
    {
        return ['type' => 'string', 'x-options' => ['operation' => $operation, 'field' => $field]];
    }

    /**
     * A marked field at any depth is read by its dotted path; a nullable string may carry the marker; a payload
     * without markers has none.
     *
     * @return void
     */
    public function testReadsTheMarkedFieldsByTheirPath()
    {
        $trigger = new TriggerDescriptor('item.filed', self::payload(self::marked('file_item', 'type')));
        $nullable = new TriggerDescriptor('item.filed', self::payload(['type' => ['string', 'null']] + self::marked('file_item', 'type')));

        $this->assertSame(['item.type.name' => ['operation' => 'file_item', 'field' => 'type']], $trigger->optionFields());
        $this->assertSame($trigger->optionFields(), $nullable->optionFields());
        $this->assertSame([], (new TriggerDescriptor('item.filed', self::payload(['type' => 'string'])))->optionFields());
    }

    /**
     * A marker on a property that is not a string, or that is not an object of a non-empty operation and field only,
     * is refused when the descriptor is built.
     *
     * @dataProvider invalidMarkers
     * @param array $name
     * @param string $message
     * @return void
     */
    public function testRefusesAnInvalidMarker(array $name, string $message)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new TriggerDescriptor('item.filed', self::payload($name));
    }

    /**
     * @return array[]
     */
    public static function invalidMarkers(): array
    {
        $shape = 'Trigger item.filed payload field item.type.name: x-options must be an object with only operation and field, each a non-empty name.';

        return [
            'an integer' => [['type' => 'integer', 'x-options' => ['operation' => 'file_item', 'field' => 'type']], 'Trigger item.filed payload field item.type.name: x-options is only allowed on a string property.'],
            'no type' => [['x-options' => ['operation' => 'file_item', 'field' => 'type']], 'x-options is only allowed on a string property.'],
            'a list of types' => [['type' => ['string', 'integer'], 'x-options' => ['operation' => 'file_item', 'field' => 'type']], 'x-options is only allowed on a string property.'],
            'no field' => [['type' => 'string', 'x-options' => ['operation' => 'file_item']], $shape],
            'an input marker' => [['type' => 'string', 'x-options' => ['dependsOn' => []]], $shape],
            'an extra key' => [['type' => 'string', 'x-options' => ['operation' => 'file_item', 'field' => 'type', 'dependsOn' => []]], $shape],
            'a blank field' => [['type' => 'string', 'x-options' => ['operation' => 'file_item', 'field' => ' ']], $shape],
            'a list' => [['type' => 'string', 'x-options' => ['file_item', 'type']], $shape],
            'not an object' => [['type' => 'string', 'x-options' => 'file_item.type'], $shape],
        ];
    }

    /**
     * A marker that names a marked input of the connector's own operation resolves.
     *
     * @return void
     */
    public function testTheRegistryResolvesAMarkerNamingAMarkedInput()
    {
        $registry = $this->registryWith(self::marked('file_item', 'type'));

        $this->assertSame(['item.type.name' => ['operation' => 'file_item', 'field' => 'type']], $registry->trigger('fake-options', '1', 'item.filed')->optionFields());
    }

    /**
     * Acceptance: a marker naming an operation the connector does not declare, or an input of it that is missing or
     * not marked with x-options, is refused when the connector is resolved.
     *
     * @dataProvider unresolvedMarkers
     * @param string $operation
     * @param string $field
     * @param string $message
     * @return void
     */
    public function testTheRegistryRefusesAMarkerThatNamesNoMarkedInput(string $operation, string $field, string $message)
    {
        $registry = $this->registryWith(self::marked($operation, $field));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        $registry->get('fake-options');
    }

    /**
     * @return array[]
     */
    public static function unresolvedMarkers(): array
    {
        $where = 'Connector fake-options@1: trigger item.filed payload field item.type.name: x-options';

        return [
            'a missing operation' => ['make_coffee', 'type', "{$where} names the operation make_coffee, which the connector does not declare."],
            'a missing input' => ['file_item', 'board', "{$where} names the input board of the operation file_item, which is not marked with x-options."],
            'an unmarked input' => ['file_item', 'name', "{$where} names the input name of the operation file_item, which is not marked with x-options."],
        ];
    }

    /**
     * The connector catalog sends the payload schema with its markers as declared; the Jira issue events carry the
     * marker on the issue type, priority, status and project key.
     *
     * @return void
     */
    public function testTheCatalogPassesTheMarkerThrough()
    {
        $this->registryWith(self::marked('file_item', 'type'));
        $catalog = new ConnectorCatalog(new ConnectorRegistry(['fake-options' => ['1' => get_class($this->connector())]]));
        $triggers = array_column($catalog->all()[0]['triggers'], null, 'eventType');

        $this->assertSame(self::payload(self::marked('file_item', 'type')), $triggers['item.filed']['payloadSchema']);

        $jira = array_values(array_filter((new ConnectorCatalog(ConnectorRegistry::fromFile()))->all(), function ($entry) {
            return $entry['key'] === 'jira';
        }))[0];
        $fields = array_column($jira['triggers'], null, 'eventType')['jira.issue_updated']['payloadSchema']['properties']['issue']['properties']['fields']['properties'];
        $this->assertSame(['operation' => 'create_issue', 'field' => 'issueType'], $fields['issuetype']['properties']['name']['x-options']);
        $this->assertSame(['operation' => 'create_issue', 'field' => 'priority'], $fields['priority']['properties']['name']['x-options']);
        $this->assertSame(['operation' => 'transition_issue', 'field' => 'status'], $fields['status']['properties']['name']['x-options']);
        $this->assertSame(['operation' => 'create_issue', 'field' => 'project'], $fields['project']['properties']['key']['x-options']);
    }

    /**
     * @param array $name The schema of the payload field item.type.name
     * @return ConnectorRegistry A registry whose options fake also declares the trigger item.filed with that field
     */
    private function registryWith(array $name): ConnectorRegistry
    {
        self::$trigger = new TriggerDescriptor('item.filed', self::payload($name));

        return new ConnectorRegistry(['fake-options' => ['1' => get_class($this->connector())]]);
    }

    /**
     * @return OptionsFakeConnector The options fake with the trigger in self::$trigger added
     */
    private function connector(): OptionsFakeConnector
    {
        return new class extends OptionsFakeConnector {
            public function triggers(): array
            {
                return array_merge(parent::triggers(), [PayloadFieldOptionsTest::$trigger]);
            }
        };
    }
}
