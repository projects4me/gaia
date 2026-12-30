<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorCatalog;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Connectors\Asana\AsanaConnector;
use Gaia\Libraries\Integrations\Connectors\Asana\AsanaWebhooks;
use Gaia\Libraries\Integrations\Connectors\GitHub\GitHubConnector;
use Gaia\Libraries\Integrations\Connectors\GitHub\GitHubWebhooks;
use Gaia\Libraries\Integrations\Connectors\Jira\JiraConnector;
use Gaia\Libraries\Integrations\Connectors\Jira\JiraWebhooks;
use Gaia\Libraries\Integrations\Connectors\Trello\TrelloConnector;
use Gaia\Libraries\Integrations\Connectors\Trello\TrelloWebhooks;
use Gaia\Libraries\Integrations\Connectors\Monday\MondayConnector;
use Gaia\Libraries\Integrations\Connectors\Monday\MondayWebhooks;
use Gaia\Libraries\Integrations\Connectors\Redmine\RedmineConnector;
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
     * Acceptance (D-028): GitHub, Trello and Asana send their defaults, none for the site-specific fields.
     *
     * @return void
     */
    public function testGitHubTrelloAndAsanaSendTheirDefaults()
    {
        $entries = [];
        foreach ((new ConnectorCatalog(ConnectorRegistry::fromFile()))->all() as $entry) {
            if ($entry['latest']) {
                $entries[$entry['key']] = [
                    array_column($entry['triggers'], 'defaultMappings', 'eventType'),
                    array_column($entry['operations'], 'defaultInputs', 'name'),
                ];
            }
        }

        [$triggers, $operations] = $entries['github'];
        $this->assertSame(['create_issue' => GitHubWebhooks::CREATE_ISSUE_RELEASE_DEFAULTS], $triggers[GitHubWebhooks::EVENT_RELEASE]);
        $this->assertSame('{}', json_encode($triggers[GitHubWebhooks::EVENT_PUSH]));
        $this->assertSame(['issue' => GitHubConnector::RELEASE_INPUT_DEFAULTS], $operations[GitHubConnector::OP_CREATE_RELEASE]);
        $this->assertSame(['issue' => GitHubConnector::COMMENT_INPUT_DEFAULTS], $operations[GitHubConnector::OP_CREATE_ISSUE_COMMENT]);
        $this->assertSame('{}', json_encode($operations[GitHubConnector::OP_CREATE_TAG]));

        [$triggers, $operations] = $entries['trello'];
        $this->assertSame(['create_issue' => TrelloWebhooks::CREATE_ISSUE_CARD_DEFAULTS], $triggers[TrelloWebhooks::EVENT_CARD_CREATED]);
        $this->assertSame(['create_issue' => TrelloWebhooks::CREATE_ISSUE_CARD_DEFAULTS], $triggers[TrelloWebhooks::EVENT_CARD_UPDATED]);
        $this->assertSame(['create_issue' => TrelloWebhooks::CREATE_ISSUE_COMMENT_DEFAULTS], $triggers[TrelloWebhooks::EVENT_CARD_COMMENTED]);
        $this->assertSame(['issue' => TrelloConnector::ISSUE_INPUT_DEFAULTS], $operations[TrelloConnector::OP_CREATE_CARD]);
        $this->assertSame(['issue' => TrelloConnector::ISSUE_INPUT_DEFAULTS], $operations[TrelloConnector::OP_UPDATE_CARD]);
        $this->assertSame('{}', json_encode($operations[TrelloConnector::OP_MOVE_CARD]));

        [$triggers, $operations] = $entries['asana'];
        $this->assertSame(['create_issue' => AsanaWebhooks::CREATE_ISSUE_TASK_DEFAULTS], $triggers[AsanaWebhooks::EVENT_TASK_ADDED]);
        $this->assertSame(['create_issue' => AsanaWebhooks::CREATE_ISSUE_TASK_DEFAULTS], $triggers[AsanaWebhooks::EVENT_TASK_CHANGED]);
        $this->assertSame(['create_issue' => AsanaWebhooks::CREATE_ISSUE_STORY_DEFAULTS], $triggers[AsanaWebhooks::EVENT_STORY_ADDED]);
        $this->assertSame(['issue' => AsanaConnector::ISSUE_INPUT_DEFAULTS], $operations[AsanaConnector::OP_CREATE_TASK]);
        $this->assertSame(['issue' => AsanaConnector::ISSUE_INPUT_DEFAULTS], $operations[AsanaConnector::OP_UPDATE_TASK]);
        $this->assertSame('{}', json_encode($operations[AsanaConnector::OP_MOVE_TO_SECTION]));
    }

    /**
     * Acceptance (D-028): monday.com's item triggers send a create_issue subject from the item name, its
     * create_item and update_item operations the name from an issue; its create_update trigger and other operations send none.
     *
     * @return void
     */
    public function testSendsMondaysDefaultMappingsAndInputs()
    {
        $monday = $this->latest('monday');
        $triggers = array_column($monday['triggers'], 'defaultMappings', 'eventType');
        $operations = array_column($monday['operations'], 'defaultInputs', 'name');

        $mappings = ['create_issue' => ['subject' => '{event.pulseName}']];
        $this->assertSame($mappings, $triggers[MondayWebhooks::EVENT_CREATE_PULSE]);
        $this->assertSame($mappings, $triggers[MondayWebhooks::EVENT_UPDATE_COLUMN_VALUE]);
        $this->assertSame($mappings, $triggers[MondayWebhooks::EVENT_CHANGE_STATUS]);
        $this->assertSame('{}', json_encode($triggers[MondayWebhooks::EVENT_CREATE_UPDATE]));
        $this->assertSame(['issue' => ['name' => '{resource.subject}']], $operations[MondayConnector::OP_CREATE_ITEM]);
        $this->assertSame(['issue' => ['name' => '{resource.subject}']], $operations[MondayConnector::OP_UPDATE_ITEM]);
        $this->assertSame('{}', json_encode($operations[MondayConnector::OP_SET_STATUS]));
        $this->assertSame('{}', json_encode($operations[MondayConnector::OP_GET_ITEM]));
    }

    /**
     * Acceptance (D-028): Redmine has no triggers; create_issue and update_issue send subject and description, and no
     * priority, tracker or project (the instance's own ids).
     *
     * @return void
     */
    public function testSendsRedminesDefaultInputsOnly()
    {
        $redmine = $this->latest('redmine');
        $operations = array_column($redmine['operations'], 'defaultInputs', 'name');

        $this->assertSame([], $redmine['triggers']);
        $expected = ['issue' => ['subject' => '{resource.subject}', 'description' => '{resource.description}']];
        $this->assertSame($expected, $operations[RedmineConnector::OP_CREATE_ISSUE]);
        $this->assertSame($expected, $operations[RedmineConnector::OP_UPDATE_ISSUE]);
        $this->assertSame('{}', json_encode($operations[RedmineConnector::OP_SET_STATUS]));
        $this->assertSame('{}', json_encode($operations[RedmineConnector::OP_ADD_NOTE]));
        $this->assertSame('{}', json_encode($operations[RedmineConnector::OP_GET_ISSUE]));
    }

    /**
     * @param string $key
     * @return array The latest catalog entry of the connector
     */
    private function latest(string $key): array
    {
        $entries = (new ConnectorCatalog(ConnectorRegistry::fromFile()))->all();

        return array_values(array_filter($entries, static fn(array $entry): bool => $entry['key'] === $key && $entry['latest']))[0];
    }

    /**
     * A connector without defaults sends an empty object on each trigger and operation, never a list.
     *
     * @return void
     */
    public function testAConnectorWithoutDefaultsSendsEmptyObjects()
    {
        foreach ($this->entries() as $entry) {
            if (in_array($entry['key'], ['jira', 'github', 'trello', 'asana'], true)) {
                continue;
            }
            foreach ($entry['operations'] as $operation) {
                $this->assertSame('{}', json_encode($operation['defaultInputs']));
            }
            foreach ($entry['triggers'] as $trigger) {
                $this->assertSame('{}', json_encode($trigger['defaultMappings']));
            }
        }
    }
}
