<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorCatalog;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Connectors\Jira\JiraConnector;
use Gaia\Libraries\Integrations\Connectors\Jira\JiraWebhooks;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ConnectorCatalog: one entry per connector version, the latest flagged, and the connector's
 * fields, operations and triggers described.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorCatalogTest extends TestCase
{
    /**
     * @return array[]
     */
    private function entries(): array
    {
        return (new ConnectorCatalog(ConnectorRegistry::fromFile(__DIR__ . '/fixtures/integrations.php')))->all();
    }

    /**
     * @return void
     */
    public function testListsEachVersionAndFlagsTheLatest()
    {
        $entries = $this->entries();

        $this->assertSame(['1', '2'], array_column($entries, 'version'));
        $this->assertSame([false, true], array_column($entries, 'latest'));
        $this->assertSame('fake', $entries[0]['key']);
    }

    /**
     * @return void
     */
    public function testDescribesFieldsOperationsAndTriggers()
    {
        $entry = $this->entries()[0];

        $this->assertSame(
            ['name' => 'token', 'label' => 'API token', 'type' => 'string', 'required' => true, 'secret' => true],
            $entry['configFields'][2]
        );
        $this->assertEqualsCanonicalizing(
            ['name', 'sideEffectClass', 'inputSchema', 'outputSchema', 'businessOutcomes', 'idempotent', 'defaultInputs'],
            array_keys($entry['operations'][0])
        );
        $this->assertSame(['item.created', 'item.deleted'], array_column($entry['triggers'], 'eventType'));
    }

    /**
     * @return void
     */
    public function testAnEmptyRegistryHasNoEntries()
    {
        $this->assertSame([], (new ConnectorCatalog(new ConnectorRegistry([])))->all());
    }

    /**
     * @return void
     */
    public function testConfigFieldsCarryOnlyTheirDescription()
    {
        foreach ($this->entries() as $entry) {
            foreach ($entry['configFields'] as $field) {
                $this->assertSame(['name', 'label', 'type', 'required', 'secret'], array_keys($field));
            }
        }
    }

    /**
     * Acceptance (D-028): Jira's issue triggers send their create_issue defaults and its create_issue and
     * update_issue operations their issue inputs; every other trigger and operation sends an empty object.
     *
     * @return void
     */
    public function testSendsJirasDefaultMappingsAndInputs()
    {
        $entries = (new ConnectorCatalog(ConnectorRegistry::fromFile()))->all();
        $jira = array_values(array_filter($entries, static fn(array $entry): bool => $entry['key'] === 'jira' && $entry['latest']))[0];
        $triggers = array_column($jira['triggers'], 'defaultMappings', 'eventType');
        $operations = array_column($jira['operations'], 'defaultInputs', 'name');

        $issueMappings = ['create_issue' => JiraWebhooks::CREATE_ISSUE_DEFAULTS];
        $this->assertSame($issueMappings, $triggers[JiraWebhooks::EVENT_ISSUE_CREATED]);
        $this->assertSame($issueMappings, $triggers[JiraWebhooks::EVENT_ISSUE_UPDATED]);
        $this->assertSame('{}', json_encode($triggers[JiraWebhooks::EVENT_COMMENT_CREATED]));
        $this->assertSame(
            ['summary' => '{resource.subject}', 'description' => '{resource.description}'],
            array_slice($operations[JiraConnector::OP_CREATE_ISSUE]['issue'], 0, 2)
        );
        $this->assertSame(['issue' => JiraConnector::ISSUE_INPUT_DEFAULTS], $operations[JiraConnector::OP_UPDATE_ISSUE]);
        $this->assertSame('{}', json_encode($operations['get_issue']));
    }

    /**
     * A connector without defaults sends an empty object on each trigger and operation, never a list.
     *
     * @return void
     */
    public function testAConnectorWithoutDefaultsSendsEmptyObjects()
    {
        foreach ($this->entries() as $entry) {
            foreach ($entry['operations'] as $operation) {
                $this->assertSame('{}', json_encode($operation['defaultInputs']));
            }
            foreach ($entry['triggers'] as $trigger) {
                $this->assertSame('{}', json_encode($trigger['defaultMappings']));
            }
        }
    }
}
