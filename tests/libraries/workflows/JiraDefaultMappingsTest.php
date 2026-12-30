<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Integrations\Connectors\Jira\JiraConnector;
use Gaia\Libraries\Integrations\Connectors\Jira\JiraWebhooks;
use Gaia\Libraries\Integrations\IssuePayloadBuilder;
use Gaia\Libraries\Workflows\ExpressionResolver;
use Gaia\Libraries\Workflows\RunContext;
use Gaia\Libraries\Workflows\WorkflowKind;
use PHPUnit\Framework\TestCase;

/**
 * Tests of the Jira connector's default mappings (Integrations D-028) as a run resolves them: a create_issue step
 * filled with only the issue.created defaults takes the issue's summary, description and priority from the
 * delivery, and the create_issue and update_issue inputs read an issue's integration payload.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JiraDefaultMappingsTest extends TestCase
{
    /**
     * @var string
     */
    private $workspace;

    /**
     * @var IssueCreatingActions
     */
    private $fixture;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->workspace = 'odt-ws-' . substr(md5(uniqid('', true)), 0, 12);
        $this->fixture = new IssueCreatingActions($this->workspace);
    }

    /**
     * Acceptance: a dry run of a Jira issue.created flow whose create_issue step holds only the defaults (and the
     * project an integration flow must name) previews the issue with the sample payload's summary and description.
     *
     * @return void
     */
    public function testADryRunWithOnlyTheDefaultsTakesTheIssueFromTheDelivery()
    {
        $preview = $this->preview(self::delivery(['name' => 'Highest']));

        $this->assertSame('Issue', $preview['model']);
        $this->assertSame('new', $preview['id']);
        $this->assertSame('Checkout fails on Safari', $preview['fields']['subject']['after']);
        $this->assertSame('Steps: open the cart, pay.', $preview['fields']['description']['after']);
        $this->assertSame('critical', $preview['fields']['priority']['after']);
        $this->assertSame([], $this->fixture->records->writes);
    }

    /**
     * Jira's priority names map to Gaia's; another name, or none, is medium.
     *
     * @return void
     */
    public function testThePriorityMapsJiraNamesAndFallsBackToMedium()
    {
        $this->assertSame('high', $this->preview(self::delivery(['name' => 'High']))['fields']['priority']['after']);
        $this->assertSame('low', $this->preview(self::delivery(['name' => 'Lowest']))['fields']['priority']['after']);
        $this->assertSame('medium', $this->preview(self::delivery(['name' => 'P1']))['fields']['priority']['after']);
        $this->assertSame('medium', $this->preview(self::delivery(null))['fields']['priority']['after']);
    }

    /**
     * create_issue and update_issue pre-fill the Jira fields from an issue's integration payload, mapping Gaia's
     * priority to Jira's name.
     *
     * @return void
     */
    public function testTheOperationInputsReadTheIssuePayload()
    {
        $resolver = new ExpressionResolver();
        $values = ['resource' => ['subject' => 'Ship it', 'description' => 'Today', 'priority' => 'critical']];

        $inputs = [];
        foreach (JiraConnector::ISSUE_INPUT_DEFAULTS as $input => $value) {
            $inputs[$input] = $resolver->resolve($value, $values);
        }

        $this->assertSame(['summary' => 'Ship it', 'description' => 'Today', 'priority' => 'Highest'], $inputs);
        $this->assertSame('Medium', $resolver->resolve(JiraConnector::ISSUE_INPUT_DEFAULTS['priority'], ['resource' => ['priority' => 'other']]));
        $this->assertSame('Highest', $resolver->resolve(JiraConnector::ISSUE_INPUT_DEFAULTS['priority'], ['resource' => ['priority' => 'blocker']]));
    }

    /**
     * The operation defaults read only fields the issue's integration payload carries.
     *
     * @return void
     */
    public function testTheOperationInputsReadFieldsOfTheIssuePayload()
    {
        $this->assertContains('subject', IssuePayloadBuilder::FIELDS);
        $this->assertContains('description', IssuePayloadBuilder::FIELDS);
        $this->assertContains('priority', IssuePayloadBuilder::FIELDS);
    }

    /**
     * @param  array $delivery The Jira webhook body
     * @return array The create_issue step's preview
     */
    private function preview(array $delivery)
    {
        $context = new RunContext(
            'run-1',
            ['id' => 'wf-1', 'name' => 'Jira in', 'version' => 1, 'kind' => WorkflowKind::INTEGRATION_FLOW, 'workspaceId' => $this->workspace],
            'user-service',
            ['eventName' => 'inbound_webhook', 'eventType' => JiraWebhooks::EVENT_ISSUE_CREATED, 'event' => $delivery, 'linked' => null, 'remote' => null]
        );

        return $this->fixture->actions->action('create_issue')->preview(
            JiraWebhooks::CREATE_ISSUE_DEFAULTS + ['projectId' => 'project-jira'],
            $context
        );
    }

    /**
     * A jira:issue_created body, as the trigger's payload schema describes it.
     *
     * @param  array|null $priority
     * @return array
     */
    private static function delivery($priority)
    {
        return [
            'webhookEvent' => 'jira:issue_created',
            'timestamp' => 1767000000000,
            'issue' => [
                'id' => '10001',
                'key' => 'SHOP-12',
                'fields' => [
                    'summary' => 'Checkout fails on Safari',
                    'description' => 'Steps: open the cart, pay.',
                    'priority' => $priority,
                    'issuetype' => ['id' => '1', 'name' => 'Bug'],
                ],
            ],
        ];
    }
}
