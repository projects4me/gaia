<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\Connectors\Asana\AsanaWebhooks;
use Gaia\Libraries\Integrations\Connectors\GitHub\GitHubWebhooks;
use Gaia\Libraries\Integrations\Connectors\Monday\MondayWebhooks;
use Gaia\Libraries\Integrations\Connectors\Trello\TrelloWebhooks;
use Gaia\Libraries\Integrations\TriggerDescriptor;
use Gaia\Tests\Libraries\Security\JsonSchemaSubset;
use PHPUnit\Framework\TestCase;

/**
 * The payload schemas of the GitHub, Trello, Asana and monday.com triggers describe the fields flows map from, and
 * a recorded sample of each trigger conforms to its schema. (Redmine sends no webhooks: Integrations D-024.)
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WebhookPayloadSchemaTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/fixtures/';

    /**
     * @return array<string, array{TriggerDescriptor[], string, string, string[]}>
     */
    public static function samples(): array
    {
        $asana = json_decode((string) file_get_contents(self::FIXTURES . 'asana/webhook_events.json'), true)['events'];
        $monday = function (string $name): string {
            return trim(explode("\n", (string) file_get_contents(self::FIXTURES . 'monday/delivery_' . $name . '.json'))[0]);
        };
        $github = (new GitHubWebhooks())->triggers();
        $trello = (new TrelloWebhooks())->triggers();
        $asanaTriggers = (new AsanaWebhooks())->triggers();
        $mondayTriggers = (new MondayWebhooks())->triggers();

        return [
            'github release' => [$github, 'release', self::file('github/webhook_release'), ['release.body', 'release.author', 'release.name', 'release.html_url', 'release.prerelease']],
            'github push' => [$github, 'push', self::file('github/webhook_push'), ['head_commit.message', 'head_commit.author', 'pusher', 'commits', 'compare']],
            'github deployment_status' => [$github, 'deployment_status', self::file('github/webhook_deployment_status'), ['deployment_status.description', 'deployment_status.target_url', 'deployment.creator', 'repository']],
            'trello created' => [$trello, 'trello.card_created', self::file('trello/webhook_card_created'), ['action.data.card.desc', 'action.data.card.due', 'action.memberCreator', 'action.data.list.name']],
            'trello updated' => [$trello, 'trello.card_updated', self::file('trello/webhook_card_updated'), ['action.data.card.name', 'action.data.listAfter.name', 'action.data.board.name']],
            'trello commented' => [$trello, 'trello.card_commented', self::file('trello/webhook_card_commented'), ['action.data.text', 'action.memberCreator.fullName']],
            'asana task added' => [$asanaTriggers, 'asana.task_added', json_encode($asana[0]), ['resource.name', 'user.name', 'parent.name', 'created_at']],
            'asana task changed' => [$asanaTriggers, 'asana.task_changed', json_encode($asana[1]), ['change.field', 'change.new_value']],
            'asana story added' => [$asanaTriggers, 'asana.story_added', json_encode($asana[2]), ['resource.resource_subtype', 'parent.gid']],
            'monday created' => [$mondayTriggers, 'monday.create_pulse', $monday('create_pulse'), ['event.pulseName', 'event.groupName', 'event.columnValues']],
            'monday status' => [$mondayTriggers, 'monday.change_status_column_value', $monday('update_column'), ['event.value', 'event.previousValue', 'event.columnTitle', 'event.changedAt']],
            'monday update' => [$mondayTriggers, 'monday.create_update', $monday('create_update'), ['event.textBody', 'event.body']],
        ];
    }

    /**
     * @dataProvider samples
     */
    public function testTheSampleConformsToItsSchemaAndTheSchemaNamesTheMappableFields(array $triggers, string $eventType, string $sample, array $paths)
    {
        $schema = $this->schemaOf($triggers, $eventType);

        $this->assertSame([], JsonSchemaSubset::violations(json_decode($sample), $schema), $eventType);
        foreach ($paths as $path) {
            $this->assertTrue($this->declares($schema, explode('.', $path)), $eventType . ' declares ' . $path);
        }
    }

    public function testRequiredFieldsStayAsTheyWere()
    {
        $required = function (array $triggers): array {
            return array_map(function (TriggerDescriptor $trigger) {
                return $trigger->payloadSchema()['required'];
            }, $triggers);
        };

        $this->assertSame([['deployment_status', 'deployment'], ['action', 'release'], ['ref', 'after']], $required((new GitHubWebhooks())->triggers()));
        $this->assertSame([['action'], ['action'], ['action']], $required((new TrelloWebhooks())->triggers()));
        $this->assertSame([['action', 'resource'], ['action', 'resource'], ['action', 'resource']], $required((new AsanaWebhooks())->triggers()));
    }

    private static function file(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES . $name . '.json');
    }

    private function schemaOf(array $triggers, string $eventType): object
    {
        foreach ($triggers as $trigger) {
            if ($trigger->eventType() === $eventType) {
                return json_decode(json_encode($trigger->payloadSchema()));
            }
        }
        $this->fail('No trigger ' . $eventType);
    }

    private function declares(object $schema, array $path): bool
    {
        foreach ($path as $step) {
            if (!isset($schema->properties->$step)) {
                return false;
            }
            $schema = $schema->properties->$step;
        }

        return true;
    }
}
