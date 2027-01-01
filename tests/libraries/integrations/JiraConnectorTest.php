<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Connectors\Jira\JiraAdf;
use Gaia\Libraries\Integrations\Connectors\Jira\JiraConnector;
use Gaia\Libraries\Integrations\Connectors\Jira\JiraWebhooks;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\Http\DestinationPolicy;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\Http\HostResolver;
use Gaia\Libraries\Integrations\Http\HttpLimits;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Workflows\SideEffectClass;
use Gaia\Tests\Libraries\Security\JsonSchemaSubset;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Phalcon\Di\Di;
use PHPUnit\Framework\TestCase;

/**
 * The Jira Cloud connector against recorded Jira responses (fixtures/jira), with no live calls: the five operations,
 * links, masked previews, the error classes, the read-only connection test and signed webhooks (Integrations D-020).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JiraConnectorTest extends TestCase
{
    const FIXTURES = __DIR__ . '/fixtures/jira/';
    const SITE = 'https://example.atlassian.net';
    const TOKEN = 'jira-api-token-1234';

    /**
     * Requests the mock handler received.
     *
     * @var array
     */
    private $history = [];

    public function testTheTriggerSchemasDescribeTheMappableFieldsAndRecordedDeliveriesValidate()
    {
        $triggers = [];
        foreach ($this->connector([])->triggers() as $trigger) {
            $triggers[$trigger->eventType()] = $trigger->payloadSchema();
        }
        $paths = ['description', 'issuetype', 'priority', 'status', 'labels', 'project', 'assignee', 'reporter', 'created', 'updated', 'duedate'];
        foreach (['jira.issue_created', 'jira.issue_updated', 'jira.comment_created'] as $type) {
            foreach ($paths as $path) {
                $this->assertArrayHasKey($path, $triggers[$type]['properties']['issue']['properties']['fields']['properties'], $type);
            }
            $this->assertEqualsCanonicalizing(['accountId', 'displayName', 'emailAddress'], array_keys($triggers[$type]['properties']['user']['properties']), $type);
        }
        $this->assertEqualsCanonicalizing(['id', 'body', 'author', 'created'], array_keys($triggers['jira.comment_created']['properties']['comment']['properties']));
        $this->assertSame(['webhookEvent', 'issue'], $triggers['jira.issue_created']['required']);
        $this->assertSame(['id', 'key'], $triggers['jira.issue_created']['properties']['issue']['required']);

        foreach (['webhook_issue_created' => 'jira.issue_created', 'webhook_issue_updated' => 'jira.issue_updated', 'webhook_comment_created' => 'jira.comment_created'] as $fixture => $type) {
            $violations = JsonSchemaSubset::violations(json_decode(self::body($fixture)), json_decode(json_encode($triggers[$type])));
            $this->assertSame([], $violations, $fixture);
        }
    }

    public function testTheTriggerSchemasAcceptAtlassianDocumentFormatAndNullValues()
    {
        $schemas = [];
        foreach ($this->connector([])->triggers() as $trigger) {
            $schemas[$trigger->eventType()] = json_decode(json_encode($trigger->payloadSchema()));
        }

        $issue = json_decode(self::body('webhook_issue_created'), true);
        $issue['issue']['fields']['description'] = 'Hi';
        $this->assertSame([], JsonSchemaSubset::violations(json_decode(json_encode($issue)), $schemas['jira.issue_created']), 'text description');
        $issue['issue']['fields']['description'] = null;
        $issue['issue']['fields']['reporter']['emailAddress'] = null;
        $this->assertSame([], JsonSchemaSubset::violations(json_decode(json_encode($issue)), $schemas['jira.issue_created']), 'null description and emailAddress');

        $comment = json_decode(self::body('webhook_comment_created'), true);
        $comment['comment']['body'] = 'Hi';
        $this->assertSame([], JsonSchemaSubset::violations(json_decode(json_encode($comment)), $schemas['jira.comment_created']), 'text body');
        $comment['comment']['body'] = null;
        $this->assertSame([], JsonSchemaSubset::violations(json_decode(json_encode($comment)), $schemas['jira.comment_created']), 'null body');
    }

    public function testTheRegistryResolvesJiraVersionOne()
    {
        $registry = ConnectorRegistry::fromFile();

        $connector = $registry->get('jira', '1');

        $this->assertInstanceOf(JiraConnector::class, $connector);
        $description = $connector->describe();
        $this->assertSame(['api_token'], $description->authTypes());
        $this->assertSame(['email', 'apiToken', 'webhookSecret'], $description->secretFieldNames());
        $this->assertSame(['siteUrl', 'projectKey', 'email', 'apiToken', 'webhookSecret'], array_keys($description->configFields()));
        $this->assertSame(['jira.issue_created', 'jira.issue_updated', 'jira.comment_created'], array_map(function ($trigger) {
            return $trigger->eventType();
        }, $connector->triggers()));
        $this->assertSame(OperationLink::CREATES, $registry->operation('jira', '1', 'create_issue')->link()->role());
        foreach (['update_issue', 'transition_issue', 'add_comment', 'get_issue'] as $name) {
            $link = $registry->operation('jira', '1', $name)->link();
            $this->assertTrue($link->isTargets(), $name);
            $this->assertSame('jira.issue', $link->remoteType(), $name);
        }
        $get = $registry->operation('jira', '1', 'get_issue');
        $this->assertSame(SideEffectClass::EXTERNAL_READ, $get->sideEffect());
        $this->assertNotNull($get->sampleOutput());
        $this->assertTrue($registry->operation('jira', '1', 'transition_issue')->declaresOutcome('no_transition'));
    }

    public function testDeclaresTheSitesRateLimitAndItsBucket()
    {
        $connector = new JiraConnector();

        $limit = $connector->limits()->rateLimit();
        $this->assertSame([600, 60, 20], [$limit->calls(), $limit->windowSeconds(), $limit->burst()]);
        $this->assertSame('jira-site:example.atlassian.net', $connector->rateLimitKey(new ConnectorConnection('a', ['siteUrl' => 'https://Example.atlassian.net/'])));
        $this->assertNull($connector->rateLimitKey(new ConnectorConnection('b', ['siteUrl' => 'https://evil.example.com'])));
        $this->assertNull($connector->rateLimitKey(new ConnectorConnection('c')));
    }

    public function testCreatesAnIssueWithBasicAuthAndAnAdfDescription()
    {
        $connector = $this->connector([$this->recorded(201, 'issue_created')]);

        $result = $connector->execute('create_issue', [
            'summary' => 'Fix the login redirect',
            'description' => "First line\nsecond line\n\nNext paragraph",
            'issueType' => 'Bug',
            'labels' => ['login', 'login', 'p1'],
        ], $this->context());

        $this->assertFalse($result->isBusinessOutcome());
        $this->assertSame(['remoteId' => '10002', 'remoteKey' => 'PROJ-42', 'remoteUrl' => self::SITE . '/browse/PROJ-42'], $result->output());
        [$create] = $this->requests();
        $this->assertSame('POST', $create->getMethod());
        $this->assertSame(self::SITE . '/rest/api/3/issue', (string) $create->getUri());
        $this->assertSame('Basic ' . base64_encode('flows@example.com:' . self::TOKEN), $create->getHeaderLine('Authorization'));
        $this->assertSame([
            'fields' => [
                'project' => ['key' => 'PROJ'],
                'summary' => 'Fix the login redirect',
                'issuetype' => ['name' => 'Bug'],
                'description' => [
                    'type' => 'doc',
                    'version' => 1,
                    'content' => [
                        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'First line'], ['type' => 'hardBreak'], ['type' => 'text', 'text' => 'second line']]],
                        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Next paragraph']]],
                    ],
                ],
                'labels' => ['login', 'p1'],
            ],
            'properties' => [['key' => 'gaia', 'value' => ['idempotencyKey' => 'key-1']]],
        ], json_decode((string) $create->getBody(), true));
    }

    public function testCreateUsesTheInputsProjectAndDefaultsTheIssueType()
    {
        $connector = $this->connector([$this->recorded(201, 'issue_created')]);

        $connector->execute('create_issue', ['summary' => 'S', 'project' => 'ops'], $this->context());

        $body = json_decode((string) $this->requests()[0]->getBody(), true);
        $this->assertSame(['key' => 'OPS'], $body['fields']['project']);
        $this->assertSame(['name' => 'Task'], $body['fields']['issuetype']);
        $this->assertArrayNotHasKey('description', $body['fields']);
    }

    public function testCreateAndUpdateSendThePriorityByName()
    {
        $connector = $this->connector([$this->recorded(201, 'issue_created'), new Response(204)]);

        $connector->execute('create_issue', ['summary' => 'S', 'priority' => ' High '], $this->context());
        $connector->execute('update_issue', ['remoteId' => '10002', 'priority' => 'Low'], $this->context());

        [$create, $update] = $this->requests();
        $this->assertSame(['name' => 'High'], json_decode((string) $create->getBody(), true)['fields']['priority']);
        $this->assertSame(['fields' => ['priority' => ['name' => 'Low']]], json_decode((string) $update->getBody(), true));
    }

    public function testThePreviewShowsThePriority()
    {
        $connector = $this->connector([]);

        $create = $connector->preview('create_issue', ['summary' => 'S', 'priority' => 'High'], $this->context());
        $update = $connector->preview('update_issue', ['remoteId' => '10002', 'priority' => 'Low'], $this->context());

        $this->assertSame(['name' => 'High'], $create->body()['fields']['priority']);
        $this->assertSame(['name' => 'Low'], $update->body()['fields']['priority']);
    }

    public function testAMultiLinePriorityIsRefused()
    {
        $connector = $this->connector([]);

        $error = $this->failure(function () use ($connector) {
            $connector->execute('update_issue', ['remoteId' => '10002', 'priority' => "High\nLow"], $this->context());
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testABlankPriorityOnUpdateAloneIsRefusedAndOnCreateIgnored()
    {
        $connector = $this->connector([]);

        $error = $this->failure(function () use ($connector) {
            $connector->execute('update_issue', ['remoteId' => '10002', 'priority' => ' '], $this->context());
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testTheMarkedFieldsOfTheOperationsOfferTheSitesChoices()
    {
        $registry = ConnectorRegistry::fromFile();

        $this->assertSame(['project' => [], 'issueType' => ['project'], 'priority' => []], $registry->operation('jira', '1', 'create_issue')->optionFields());
        $this->assertSame(['priority' => []], $registry->operation('jira', '1', 'update_issue')->optionFields());
        $this->assertSame(['status' => []], $registry->operation('jira', '1', 'transition_issue')->optionFields());
    }

    public function testListsTheProjectsTheAccountCanCreateIssuesIn()
    {
        $connector = $this->connector([$this->recorded(200, 'projects_create')]);

        $options = $connector->fieldOptions($this->connection(), 'create_issue', 'project', []);

        $this->assertSame([['OPS', 'OPS — Operations'], ['PROJ', 'PROJ — Project']], $this->pairs($options));
        $uri = $this->requests()[0]->getUri();
        $this->assertSame('/rest/api/3/project/search', $uri->getPath());
        $this->assertStringContainsString('action=create', $uri->getQuery());
    }

    public function testListsTheIssueTypesOfTheProjectInContext()
    {
        $connector = $this->connector([$this->recorded(200, 'issue_types')]);

        $options = $connector->fieldOptions($this->connection(), 'create_issue', 'issueType', ['project' => 'ops']);

        $this->assertSame([['Task', 'Task'], ['Bug', 'Bug'], ['Sub-task', 'Sub-task']], $this->pairs($options));
        $this->assertSame('/rest/api/3/issue/createmeta/OPS/issuetypes', $this->requests()[0]->getUri()->getPath());
    }

    public function testIssueTypesFallBackToTheConnectionsProject()
    {
        $connector = $this->connector([$this->recorded(200, 'issue_types')]);

        $connector->fieldOptions($this->connection(), 'create_issue', 'issueType', []);

        $this->assertSame('/rest/api/3/issue/createmeta/PROJ/issuetypes', $this->requests()[0]->getUri()->getPath());
    }

    public function testABlankPriorityOnCreateLeavesTheProjectDefault()
    {
        $connector = $this->connector([$this->recorded(201, 'issue_created')]);

        $connector->execute('create_issue', ['summary' => 'S', 'priority' => ' '], $this->context());

        $this->assertArrayNotHasKey('priority', json_decode((string) $this->requests()[0]->getBody(), true)['fields']);
    }

    public function testIssueTypesOfAnInvalidProjectAreEmptyAndCallNothing()
    {
        $connector = $this->connector([]);

        $this->assertSame([], $connector->fieldOptions($this->connection(), 'create_issue', 'issueType', ['project' => 'not a key!']));
        $this->assertSame([], $this->requests());
    }

    public function testIssueTypesWithoutAnyProjectAreTheSitesTypesByDistinctName()
    {
        $connector = $this->connector([$this->recorded(200, 'issue_types_site'), $this->recorded(200, 'issue_types_site')]);

        $options = $connector->fieldOptions($this->connection(['projectKey' => '']), 'create_issue', 'issueType', []);
        $blank = $connector->fieldOptions($this->connection(['projectKey' => '']), 'create_issue', 'issueType', ['project' => ' ']);

        $this->assertSame([['Task', 'Task'], ['Bug', 'Bug'], ['Epic', 'Epic']], $this->pairs($options));
        $this->assertSame($this->pairs($options), $this->pairs($blank));
        $this->assertSame(['/rest/api/3/issuetype', '/rest/api/3/issuetype'], array_map(function ($request) {
            return $request->getUri()->getPath();
        }, $this->requests()));
    }

    public function testABlankProjectInContextFallsBackToTheConnectionsProject()
    {
        $connector = $this->connector([$this->recorded(200, 'issue_types')]);

        $connector->fieldOptions($this->connection(), 'create_issue', 'issueType', ['project' => '']);

        $this->assertSame('/rest/api/3/issue/createmeta/PROJ/issuetypes', $this->requests()[0]->getUri()->getPath());
    }

    public function testTheIssueEventsMarkTheirIssueTypePriorityStatusAndProjectWithTheOperationInputs()
    {
        $expected = [
            'issue.fields.issuetype.name' => ['operation' => 'create_issue', 'field' => 'issueType'],
            'issue.fields.priority.name' => ['operation' => 'create_issue', 'field' => 'priority'],
            'issue.fields.status.name' => ['operation' => 'transition_issue', 'field' => 'status'],
            'issue.fields.project.key' => ['operation' => 'create_issue', 'field' => 'project'],
        ];
        foreach (ConnectorRegistry::fromFile()->get('jira', '1')->triggers() as $trigger) {
            $this->assertSame($expected, $trigger->optionFields(), $trigger->eventType());
        }
    }

    public function testListsThePrioritiesAndTheDistinctStatuses()
    {
        $connector = $this->connector([$this->recorded(200, 'priorities'), $this->recorded(200, 'statuses')]);

        $priorities = $connector->fieldOptions($this->connection(), 'create_issue', 'priority', []);
        $statuses = $connector->fieldOptions($this->connection(), 'transition_issue', 'status', []);

        $this->assertSame([['Highest', 'Highest'], ['High', 'High'], ['Medium', 'Medium'], ['Low', 'Low']], $this->pairs($priorities));
        $this->assertSame([['To Do', 'To Do'], ['In Progress', 'In Progress'], ['Done', 'Done']], $this->pairs($statuses));
        $this->assertSame(['/rest/api/3/priority', '/rest/api/3/status'], array_map(function ($request) {
            return $request->getUri()->getPath();
        }, $this->requests()));
    }

    public function testAFailedChoicesCallIsClassedLikeAnyOther()
    {
        $connector = $this->connector([$this->recorded(401, 'unauthorized')]);

        $error = $this->failure(function () use ($connector) {
            $connector->fieldOptions($this->connection(), 'create_issue', 'priority', []);
        });

        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());
    }

    public function testListsTheCustomFieldsOfTheIssueTriggersByTheirSchemaType()
    {
        $connector = $this->connector([$this->recorded(200, 'fields')]);

        $fields = $connector->customFields($this->connection(), 'jira.issue_created');

        $this->assertSame([
            ['issue.fields.customfield_10042.value', 'Application', 'string'],
            ['issue.fields.customfield_10043', 'Components touched', 'array'],
            ['issue.fields.customfield_10044', 'Story points', 'number'],
            ['issue.fields.customfield_10045', 'Due on', 'string'],
            ['issue.fields.customfield_10046.displayName', 'Reviewer', 'string'],
            ['issue.fields.customfield_10047', 'Sprint', 'any'],
            ['issue.fields.customfield_10048', 'Unschemed', 'any'],
            ['issue.fields.customfield_10049', 'Notes', 'any'],
        ], array_map(function ($field) {
            return [$field->path(), $field->title(), $field->type()];
        }, $fields));
        $this->assertSame('/rest/api/3/field', $this->requests()[0]->getUri()->getPath());
    }

    public function testEverySelectTypeCustomFieldIsOfferedAsItsValuePath()
    {
        $rows = [
            ['id' => 'customfield_20001', 'name' => 'Cascade', 'custom' => true, 'schema' => ['type' => 'option-with-child']],
            ['id' => 'customfield_20002', 'name' => 'Odd select', 'custom' => true,
                'schema' => ['type' => 'unfamiliar', 'custom' => 'com.atlassian.jira.plugin.system.customfieldtypes:select']],
            ['id' => 'customfield_20003', 'name' => 'Radio', 'custom' => true,
                'schema' => ['type' => 'unfamiliar', 'custom' => 'com.atlassian.jira.plugin.system.customfieldtypes:radiobuttons']],
            ['id' => 'customfield_20004', 'name' => 'Cascading', 'custom' => true,
                'schema' => ['type' => 'any', 'custom' => 'com.atlassian.jira.plugin.system.customfieldtypes:cascadingselect']],
            ['id' => 'customfield_20005', 'name' => 'Multi', 'custom' => true,
                'schema' => ['type' => 'array', 'items' => 'option', 'custom' => 'com.atlassian.jira.plugin.system.customfieldtypes:multiselect']],
            ['id' => 'customfield_20006', 'name' => 'Checks', 'custom' => true,
                'schema' => ['type' => 'array', 'items' => 'option', 'custom' => 'com.atlassian.jira.plugin.system.customfieldtypes:multicheckboxes']],
        ];
        $connector = $this->connector([new Response(200, ['Content-Type' => 'application/json'], json_encode($rows))]);

        $fields = $connector->customFields($this->connection(), 'jira.issue_created');

        $this->assertSame([
            ['issue.fields.customfield_20001.value', 'Cascade', 'string'],
            ['issue.fields.customfield_20002.value', 'Odd select', 'string'],
            ['issue.fields.customfield_20003.value', 'Radio', 'string'],
            ['issue.fields.customfield_20004.value', 'Cascading', 'string'],
            ['issue.fields.customfield_20005', 'Multi', 'array'],
            ['issue.fields.customfield_20006', 'Checks', 'array'],
        ], array_map(function ($field) {
            return [$field->path(), $field->title(), $field->type()];
        }, $fields));
    }

    public function testCommentEventsHaveNoCustomFieldsAndCallNothing()
    {
        $connector = $this->connector([]);

        $this->assertSame([], $connector->customFields($this->connection(), 'jira.comment_created'));
        $this->assertSame([], $connector->customFields($this->connection(), 'jira.bogus'));
        $this->assertSame([], $this->requests());
    }

    public function testAFailedFieldReadIsClassedLikeAnyOther()
    {
        $connector = $this->connector([$this->recorded(401, 'unauthorized')]);

        $error = $this->failure(function () use ($connector) {
            $connector->customFields($this->connection(), 'jira.issue_updated');
        });

        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());
    }

    public function testUpdatesTheLinkedIssue()
    {
        $connector = $this->connector([new Response(204)]);

        $result = $connector->execute('update_issue', ['remoteId' => '10002', 'summary' => 'New', 'labels' => ['x']], $this->context());

        $this->assertSame(['remoteId' => '10002'], $result->output());
        $request = $this->requests()[0];
        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame('/rest/api/3/issue/10002', $request->getUri()->getPath());
        $this->assertSame(['fields' => ['summary' => 'New', 'labels' => ['x']]], json_decode((string) $request->getBody(), true));
    }

    public function testTransitionsTheIssueToTheNamedStatus()
    {
        $connector = $this->connector([$this->recorded(200, 'transitions'), new Response(204)]);

        $result = $connector->execute('transition_issue', ['remoteId' => 'PROJ-42', 'status' => 'done'], $this->context());

        $this->assertSame(['remoteId' => 'PROJ-42', 'status' => 'done'], $result->output());
        [$lookup, $move] = $this->requests();
        $this->assertSame('GET', $lookup->getMethod());
        $this->assertSame('/rest/api/3/issue/PROJ-42/transitions', $lookup->getUri()->getPath());
        $this->assertSame('POST', $move->getMethod());
        $this->assertSame(['transition' => ['id' => '31']], json_decode((string) $move->getBody(), true));
    }

    public function testAStatusNoTransitionLeadsToIsTheNoTransitionOutcome()
    {
        $connector = $this->connector([$this->recorded(200, 'transitions')]);

        $result = $connector->execute('transition_issue', ['remoteId' => '10002', 'status' => 'Archived'], $this->context());

        $this->assertSame('no_transition', $result->businessOutcome());
        $this->assertSame(['In Progress', 'Done'], $result->output()['available']);
        $this->assertCount(1, $this->requests(), 'nothing is moved');
    }

    public function testCommentsOnTheIssue()
    {
        $connector = $this->connector([$this->recorded(201, 'comment')]);

        $result = $connector->execute('add_comment', ['remoteId' => '10002', 'body' => 'Released'], $this->context());

        $this->assertSame(['id' => '10100', 'remoteId' => '10002'], $result->output());
        $request = $this->requests()[0];
        $this->assertSame('/rest/api/3/issue/10002/comment', $request->getUri()->getPath());
        $this->assertSame('Released', json_decode((string) $request->getBody(), true)['body']['content'][0]['content'][0]['text']);
    }

    public function testReadsTheIssueAsPlainValues()
    {
        $connector = $this->connector([$this->recorded(200, 'issue')]);

        $result = $connector->execute('get_issue', ['remoteId' => '10002'], $this->context());

        $this->assertSame([
            'id' => '10002',
            'key' => 'PROJ-42',
            'summary' => 'Fix the login redirect',
            'description' => "Users land on a blank page.\nAfter signing in.",
            'status' => 'In Progress',
            'issueType' => 'Bug',
            'priority' => 'High',
            'labels' => ['login'],
            'url' => self::SITE . '/browse/PROJ-42',
        ], $result->output());
        $this->assertSame('GET', $this->requests()[0]->getMethod());
    }

    /**
     * Integrations D-010: each preview is the request execute sends, with the credentials masked, and calls nothing.
     */
    public function testPreviewsMatchWhatExecuteSendsAndMaskTheCredentials()
    {
        $cases = [
            ['create_issue', ['summary' => 'S', 'labels' => ['a']], $this->recorded(201, 'issue_created')],
            ['update_issue', ['remoteId' => '10002', 'summary' => 'N'], new Response(204)],
            ['add_comment', ['remoteId' => '10002', 'body' => 'B'], $this->recorded(201, 'comment')],
            ['get_issue', ['remoteId' => '10002'], $this->recorded(200, 'issue')],
        ];
        foreach ($cases as [$operation, $input, $response]) {
            $this->connector([$response])->execute($operation, $input, $this->context());
            $sent = $this->requests()[0];

            $preview = $this->connector([])->preview($operation, $input, $this->context());

            $this->assertSame([], $this->requests(), "{$operation} previews without a call");
            $this->assertSame($sent->getMethod(), $preview->method(), $operation);
            $this->assertSame((string) $sent->getUri(), $preview->url(), $operation);
            // The redactor masks values under a key named "key" (the project, the idempotency key), so compare the rest.
            $sentBody = json_decode((string) $sent->getBody(), true);
            $this->assertSame($sentBody['fields']['summary'] ?? null, $preview->body()['fields']['summary'] ?? null, $operation);
            if ($operation !== 'create_issue') {
                $this->assertSame($sentBody, $preview->body(), $operation);
            }
            $serialized = json_encode($preview->toArray());
            $this->assertStringNotContainsString(self::TOKEN, $serialized, $operation);
            $this->assertStringNotContainsString(base64_encode('flows@example.com:' . self::TOKEN), $serialized, $operation);
        }
        $transition = $this->connector([])->preview('transition_issue', ['remoteId' => '10002', 'status' => 'Done'], $this->context());
        $this->assertSame('POST', $transition->method());
        $this->assertSame(self::SITE . '/rest/api/3/issue/10002/transitions', $transition->url());
    }

    public function testInvalidInputIsNonRetryableAndSendsNothing()
    {
        $connector = $this->connector([]);
        $cases = [
            'no summary' => ['create_issue', []],
            'a multi-line summary' => ['create_issue', ['summary' => "a\nb"]],
            'a bad project' => ['create_issue', ['summary' => 'S', 'project' => 'a b']],
            'labels with a space' => ['create_issue', ['summary' => 'S', 'labels' => ['a b']]],
            'no target' => ['update_issue', ['summary' => 'S']],
            'a path in the target' => ['get_issue', ['remoteId' => '../../myself']],
            'nothing to update' => ['update_issue', ['remoteId' => '1']],
            'no status' => ['transition_issue', ['remoteId' => '1']],
            'an empty comment' => ['add_comment', ['remoteId' => '1', 'body' => ' ']],
            'an unknown operation' => ['delete_issue', ['remoteId' => '1']],
        ];
        foreach ($cases as $name => [$operation, $input]) {
            $context = $this->context();
            $error = $this->failure(function () use ($connector, $operation, $input, $context) {
                $connector->execute($operation, $input, $context);
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass(), $name);
        }
        $this->assertSame([], $this->requests());
    }

    public function testCreateWithoutAnyProjectIsRefused()
    {
        $error = $this->failure(function () {
            $this->connector([])->execute('create_issue', ['summary' => 'S'], $this->context(['projectKey' => '']));
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
    }

    public function testClassesFailures()
    {
        $cases = [
            '429 with Retry-After' => [new Response(429, ['Retry-After' => '30'], '{}'), JobError::RATE_LIMITED, '30'],
            '429 without it' => [new Response(429, [], '{}'), JobError::RATE_LIMITED, '60'],
            '401' => [$this->recorded(401, 'unauthorized'), JobError::NEEDS_ATTENTION, null],
            '403' => [$this->recorded(403, 'unauthorized'), JobError::NEEDS_ATTENTION, null],
            '400' => [$this->recorded(400, 'field_error'), JobError::NON_RETRYABLE, null],
            '404' => [$this->recorded(404, 'unauthorized'), JobError::NON_RETRYABLE, null],
            '503 error page' => [new Response(503, [], '<html>down</html>'), JobError::RETRYABLE, null],
        ];
        foreach ($cases as $name => [$response, $class, $wait]) {
            $error = $this->failure(function () use ($response) {
                $this->connector([$response])->execute('add_comment', ['remoteId' => '1', 'body' => 'B'], $this->context());
            });
            $this->assertSame($class, $error->errorClass(), $name);
            $this->assertSame($wait, $error->retryAfter(), $name);
        }
        $error = $this->failure(function () {
            $this->connector([$this->recorded(400, 'field_error')])->execute('create_issue', ['summary' => 'S'], $this->context());
        });
        $this->assertStringContainsString('summary: You must specify a summary', $error->getMessage());
    }

    public function testNetworkFailureIsRetryable()
    {
        $error = $this->failure(function () {
            $this->connector([new ConnectException('down', new Request('GET', self::SITE))])->execute('get_issue', ['remoteId' => '1'], $this->context());
        });

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
    }

    public function testASiteOutsideAtlassianNetIsRefusedBeforeAnyCall()
    {
        foreach (['http://example.atlassian.net', 'https://example.atlassian.net.evil.com', 'https://evil.com/example.atlassian.net', 'https://user@example.atlassian.net', ''] as $url) {
            $error = $this->failure(function () use ($url) {
                $this->connector([])->execute('get_issue', ['remoteId' => '1'], $this->context(['siteUrl' => $url]));
            });
            $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass(), $url);
        }
        $this->assertSame([], $this->requests());
    }

    public function testTheConnectionTestReadsTheAccountAndTheProject()
    {
        $connector = $this->connector([$this->recorded(200, 'myself'), $this->recorded(200, 'permissions_browse')]);

        $result = $connector->test($this->connection());

        $this->assertTrue($result->passed());
        [$me, $permissions] = $this->requests();
        $this->assertSame('/rest/api/3/myself', $me->getUri()->getPath());
        $this->assertSame('/rest/api/3/mypermissions', $permissions->getUri()->getPath());
        $this->assertSame('permissions=BROWSE_PROJECTS&projectKey=PROJ', $permissions->getUri()->getQuery());
        foreach ($this->requests() as $request) {
            $this->assertSame('GET', $request->getMethod());
        }
    }

    public function testTheConnectionTestWithoutAProjectOnlyReadsTheAccount()
    {
        $connector = $this->connector([$this->recorded(200, 'myself')]);

        $this->assertTrue($connector->test($this->connection(['projectKey' => '']))->passed());
        $this->assertCount(1, $this->requests());
    }

    public function testTheConnectionTestReportsAProjectTheAccountCannotBrowse()
    {
        $result = $this->connector([$this->recorded(200, 'myself'), $this->recorded(200, 'permissions_denied')])->test($this->connection());

        $this->assertFalse($result->passed());
        $this->assertSame(['BROWSE_PROJECTS'], $result->missingScopes());
    }

    public function testTheConnectionTestReportsRefusedCredentialsAndABadSite()
    {
        $refused = $this->connector([$this->recorded(401, 'unauthorized')])->test($this->connection());
        $this->assertFalse($refused->credentialsValid());

        $badSite = $this->connector([])->test($this->connection(['siteUrl' => 'https://example.com']));
        $this->assertFalse($badSite->credentialsValid());
        $this->assertSame([], $this->requests());
    }

    public function testTheConnectionTestThrowsWhenJiraCouldNotBeAsked()
    {
        $error = $this->failure(function () {
            $this->connector([new Response(503, [], '')])->test($this->connection());
        });

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
    }

    public function testVerifiesASignedDeliveryAndRefusesTheRest()
    {
        $connector = $this->connector([]);
        $body = self::body('webhook_issue_updated');
        $context = new WebhookContext($this->connection());

        $this->assertTrue($connector->verifyWebhook($this->delivery($body), $context));
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['secret' => 'other']), $context));
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['signature' => '']), $context));
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['signature' => 'sha256=' . str_repeat('0', 64)]), $context));
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['body' => $body . ' ']), $context), 'a changed body');
        $this->assertFalse($connector->verifyWebhook($this->delivery($body), new WebhookContext($this->connection(['webhookSecret' => '']))), 'no secret');
    }

    public function testReadsTheDeliveryAndNamesItsIssue()
    {
        $event = $this->connector([])->parseWebhook($this->delivery(self::body('webhook_issue_updated')), $this->connection());

        $this->assertSame('hook-delivery-1', $event->deliveryId());
        $this->assertSame('jira.issue_updated', $event->eventType());
        $this->assertSame('jira.issue', $event->remoteType());
        $this->assertSame('10002', $event->remoteId());
        $this->assertSame('PROJ-42', $event->payload()['issue']['key']);
    }

    public function testMapsJirasEventNamesAndNamesNoRecordWithoutAnIssue()
    {
        $connector = $this->connector([]);
        foreach (['jira:issue_created' => 'jira.issue_created', 'comment_created' => 'jira.comment_created', 'jira:version_released' => 'jira.version_released'] as $name => $type) {
            $event = $connector->parseWebhook($this->delivery(json_encode(['webhookEvent' => $name])), $this->connection());
            $this->assertSame($type, $event->eventType(), $name);
            $this->assertNull($event->remoteType(), $name);
            $this->assertNull($event->remoteId(), $name);
        }
    }

    public function testADeliveryWithoutItsIdOrAJsonObjectBodyIsUnreadable()
    {
        $connector = $this->connector([]);
        $body = self::body('webhook_issue_updated');
        $cases = [
            'no delivery id' => new WebhookRequest([], $body),
            'no event name' => new WebhookRequest([JiraWebhooks::HEADER_DELIVERY => 'd-1'], '{"issue":{"id":"1"}}'),
            'not JSON' => new WebhookRequest([JiraWebhooks::HEADER_DELIVERY => 'd-1'], 'payload=%7B%7D'),
            'a JSON list' => new WebhookRequest([JiraWebhooks::HEADER_DELIVERY => 'd-1'], '[1,2]'),
        ];
        foreach ($cases as $name => $request) {
            $error = $this->failure(function () use ($connector, $request) {
                $connector->parseWebhook($request, $this->connection());
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass(), $name);
        }
    }

    public function testParsingFlattensAdfRichTextFieldsToPlainText()
    {
        $adf = function (string ...$paragraphs): array {
            return ['type' => 'doc', 'version' => 1, 'content' => array_map(function ($text) {
                return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
            }, $paragraphs)];
        };
        $connector = $this->connector([]);

        $issue = json_decode(self::body('webhook_issue_created'), true);
        $issue['issue']['fields']['description'] = $adf('First', 'Second');
        $issue['issue']['fields']['environment'] = $adf('Linux');
        $payload = $connector->parseWebhook($this->delivery(json_encode($issue)), $this->connection())->payload();
        $this->assertSame("First\n\nSecond", $payload['issue']['fields']['description']);
        $this->assertSame('Linux', $payload['issue']['fields']['environment']);

        $issue['issue']['fields']['description'] = 'wiki *text*';
        $issue['issue']['fields']['environment'] = null;
        $payload = $connector->parseWebhook($this->delivery(json_encode($issue)), $this->connection())->payload();
        $this->assertSame('wiki *text*', $payload['issue']['fields']['description']);
        $this->assertNull($payload['issue']['fields']['environment']);

        $comment = json_decode(self::body('webhook_comment_created'), true);
        $comment['comment']['body'] = $adf('Hello');
        $payload = $connector->parseWebhook($this->delivery(json_encode($comment)), $this->connection())->payload();
        $this->assertSame('Hello', $payload['comment']['body']);
    }

    public function testRichTextFieldsAreTextInTheTriggerSchemas()
    {
        foreach ($this->connector([])->triggers() as $trigger) {
            $schema = $trigger->payloadSchema();
            $this->assertSame(['string', 'null'], $schema['properties']['issue']['properties']['fields']['properties']['description']['type']);
            $this->assertSame(['string', 'null'], $schema['properties']['issue']['properties']['fields']['properties']['environment']['type']);
            if ($trigger->eventType() === 'jira.comment_created') {
                $this->assertSame(['string', 'null'], $schema['properties']['comment']['properties']['body']['type']);
            }
        }
    }

    public function testAdfRoundTripsPlainText()
    {
        $this->assertSame(['type' => 'doc', 'version' => 1, 'content' => []], JiraAdf::fromText("  \n "));
        $this->assertSame("a\nb\n\nc", JiraAdf::toText(JiraAdf::fromText("a\r\nb\r\n\r\nc")));
        $this->assertSame('', JiraAdf::toText(null));
    }

    private function delivery(string $body, array $overrides = []): WebhookRequest
    {
        $signature = $overrides['signature'] ?? JiraWebhooks::signature($body, $overrides['secret'] ?? 'whsec');

        return new WebhookRequest([
            'X-Atlassian-Webhook-Identifier' => 'hook-delivery-1',
            'X-Hub-Signature' => $signature,
            'Content-Type' => 'application/json',
        ], $overrides['body'] ?? $body);
    }

    /**
     * A connector on a mock handler, with the site resolving to a public address.
     *
     * @param array $queue Responses or exceptions, in order
     * @return JiraConnector
     */
    private function connector(array $queue): JiraConnector
    {
        $this->history = [];
        $handler = Middleware::history($this->history)(new MockHandler($queue));
        $resolver = new class implements HostResolver {
            public function resolve(string $host): array
            {
                return $host === 'example.atlassian.net' ? ['104.192.136.1'] : [];
            }
        };

        return new JiraConnector(new GuardedHttpClient(new DestinationPolicy(), $resolver, new HttpLimits(), $handler, new Di()));
    }

    private function connection(array $overrides = []): ConnectorConnection
    {
        $values = array_merge([
            'siteUrl' => self::SITE,
            'projectKey' => 'PROJ',
            'email' => 'flows@example.com',
            'apiToken' => self::TOKEN,
            'webhookSecret' => 'whsec',
        ], $overrides);
        $secrets = array_intersect_key($values, array_flip(['email', 'apiToken', 'webhookSecret']));

        return new ConnectorConnection('connection-1', array_diff_key($values, $secrets), $secrets);
    }

    private function context(array $overrides = []): ExecutionContext
    {
        return new ExecutionContext($this->connection($overrides), 'key-1');
    }

    private function recorded(int $status, string $fixture): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], self::body($fixture));
    }

    private static function body(string $fixture): string
    {
        return (string) file_get_contents(self::FIXTURES . $fixture . '.json');
    }

    /**
     * @return Request[]
     */
    private function requests(): array
    {
        return array_column($this->history, 'request');
    }

    /**
     * @param \Gaia\Libraries\Integrations\FieldOption[] $options
     * @return array<int, array{0: string, 1: string}>
     */
    private function pairs(array $options): array
    {
        return array_map(function ($option) {
            return [$option->value(), $option->label()];
        }, $options);
    }

    private function failure(callable $call): ConnectorError
    {
        try {
            $call();
        } catch (ConnectorError $e) {
            return $e;
        }
        $this->fail('Expected a ConnectorError.');
    }
}
