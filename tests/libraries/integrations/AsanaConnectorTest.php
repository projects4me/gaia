<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Connectors\Asana\AsanaConnector;
use Gaia\Libraries\Integrations\Connectors\Asana\AsanaWebhooks;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\Http\DestinationPolicy;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\Http\HostResolver;
use Gaia\Libraries\Integrations\Http\HttpLimits;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\ParsesWebhookBatches;
use Gaia\Libraries\Integrations\RegisteredWebhook;
use Gaia\Libraries\Integrations\RegistersWebhooks;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookHandshake;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Telemetry\LogRedactor;
use Gaia\Libraries\Workflows\SideEffectClass;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Phalcon\Di\Di;
use PHPUnit\Framework\TestCase;

/**
 * The Asana connector against recorded Asana responses (fixtures/asana), with no live calls: the five operations,
 * links, masked previews, the error classes, the read-only connection test, webhook registration, the handshake,
 * signed deliveries and their batches (Integrations D-022).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AsanaConnectorTest extends TestCase
{
    const FIXTURES = __DIR__ . '/fixtures/asana/';
    const TOKEN = 'asana-pat-1/2345:abcdef';
    const TASK = '1209876543210001';
    const PROJECT = '1209876543210000';
    const WORKSPACE = '1209876543219999';
    const TODO = '1209876543210002';
    const DOING = '1209876543210003';
    const SECRET = 'hook-secret-from-asana';
    const CALLBACK = 'https://gaia.example.com/api/v1/integrationhook?connection=c1&secret=hooksecret&webhook=w1';

    /**
     * Requests the mock handler received.
     *
     * @var array
     */
    private $history = [];

    public function testProjectChoicesAreTheWorkspacesProjectsAcrossPages()
    {
        $connector = $this->connector([$this->recorded(200, 'projects'), $this->recorded(200, 'projects_page2')]);

        $options = $connector->fieldOptions($this->connection(), 'create_task', 'projectGid', []);

        $this->assertSame(['1209876543210000', '1209876543210010', '1209876543210011'], array_map(function ($o) {
            return $o->value();
        }, $options));
        $this->assertSame(['Roadmap', 'Backlog', 'Support'], array_map(function ($o) {
            return $o->label();
        }, $options));
        [$first, $second] = $this->requests();
        $this->assertSame('/api/1.0/projects', $first->getUri()->getPath());
        parse_str($first->getUri()->getQuery(), $query);
        $this->assertSame(self::WORKSPACE, $query['workspace']);
        $this->assertSame('false', $query['archived']);
        parse_str($second->getUri()->getQuery(), $query);
        $this->assertSame('eyJ0eXAiOiJKV1Qi', $query['offset']);
    }

    public function testProjectChoicesNeedAWorkspace()
    {
        $connector = $this->connector([]);

        $this->assertSame([], $connector->fieldOptions($this->connection(['workspaceGid' => '']), 'create_task', 'projectGid', []));
        $this->assertSame([], $this->requests());
    }

    public function testSectionChoicesOfTheContextProject()
    {
        $connector = $this->connector([$this->recorded(200, 'sections')]);

        $options = $connector->fieldOptions($this->connection(), 'move_to_section', 'sectionGid', ['projectGid' => '1209876543210010']);

        $this->assertSame([self::TODO, self::DOING, '1209876543210004'], array_map(function ($o) {
            return $o->value();
        }, $options));
        $this->assertSame(['To do', 'Doing', 'Done'], array_map(function ($o) {
            return $o->label();
        }, $options));
        $this->assertSame('/api/1.0/projects/1209876543210010/sections', $this->requests()[0]->getUri()->getPath());
    }

    public function testSectionNameChoicesFallBackToTheConnectionsProject()
    {
        $connector = $this->connector([$this->recorded(200, 'sections')]);

        $options = $connector->fieldOptions($this->connection(), 'move_to_section', 'sectionName', ['projectGid' => '']);

        $this->assertSame(['To do', 'Doing', 'Done'], array_map(function ($o) {
            return $o->value();
        }, $options));
        $this->assertSame('/api/1.0/projects/' . self::PROJECT . '/sections', $this->requests()[0]->getUri()->getPath());
    }

    public function testSectionChoicesWithoutAnyProjectAreEmpty()
    {
        $connector = $this->connector([]);

        $this->assertSame([], $connector->fieldOptions($this->connection(['projectGid' => '']), 'move_to_section', 'sectionGid', []));
        $this->assertSame([], $this->requests());
    }

    public function testSectionChoicesRefuseAProjectThatIsNotAGid()
    {
        $error = $this->failure(function () {
            $this->connector([])->fieldOptions($this->connection(), 'move_to_section', 'sectionGid', ['projectGid' => '../x']);
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
    }

    public function testChoicesSkipMalformedEmptyAndRepeatedItems()
    {
        $body = json_encode(['data' => [
            ['gid' => '1', 'name' => 'Done'], ['gid' => '2', 'name' => 'done'], ['gid' => '1', 'name' => 'Again'],
            ['gid' => '3', 'name' => '  '], ['gid' => 4, 'name' => 'Numeric'], 'junk',
        ]]);
        $connector = $this->connector([new Response(200, ['Content-Type' => 'application/json'], $body), new Response(200, ['Content-Type' => 'application/json'], $body)]);
        $context = ['projectGid' => '1209876543210010'];

        $byGid = $connector->fieldOptions($this->connection(), 'move_to_section', 'sectionGid', $context);
        $byName = $connector->fieldOptions($this->connection(), 'move_to_section', 'sectionName', $context);

        $this->assertSame(['1', '2'], array_map(function ($o) {
            return $o->value();
        }, $byGid));
        $this->assertSame(['Done', 'Again'], array_map(function ($o) {
            return $o->value();
        }, $byName));
    }

    public function testChoicesStopAtThePageCap()
    {
        $page = new Response(200, ['Content-Type' => 'application/json'], json_encode(['data' => [], 'next_page' => ['offset' => 'more']]));
        $connector = $this->connector(array_fill(0, 25, $page));

        $connector->fieldOptions($this->connection(), 'create_task', 'projectGid', []);

        $this->assertCount(20, $this->requests());
    }

    public function testChoicesFailWhenALaterPageFails()
    {
        $error = $this->failure(function () {
            $this->connector([$this->recorded(200, 'projects'), $this->recorded(403, 'error')])->fieldOptions($this->connection(), 'create_task', 'projectGid', []);
        });

        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());
    }

    public function testAFieldWithoutChoicesIsRefused()
    {
        $error = $this->failure(function () {
            $this->connector([])->fieldOptions($this->connection(), 'create_task', 'name', []);
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
    }

    public function testChoicesFailLikeACall()
    {
        $error = $this->failure(function () {
            $this->connector([$this->recorded(403, 'error')])->fieldOptions($this->connection(), 'create_task', 'projectGid', []);
        });

        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());
        $this->assertStringNotContainsString(self::TOKEN, $error->getMessage());
    }

    public function testOnlyTheMarkedFieldsHaveChoicesAndEveryInputIsLabelled()
    {
        $registry = ConnectorRegistry::fromFile();

        $this->assertSame(['projectGid' => []], $registry->operation('asana', '1', 'create_task')->optionFields());
        $this->assertSame(
            ['sectionGid' => ['projectGid'], 'sectionName' => ['projectGid'], 'projectGid' => []],
            $registry->operation('asana', '1', 'move_to_section')->optionFields()
        );
        foreach (['create_task', 'update_task', 'move_to_section', 'add_comment', 'get_task'] as $name) {
            foreach ($registry->operation('asana', '1', $name)->inputSchema()['properties'] as $field => $property) {
                $this->assertNotEmpty($property['title'] ?? '', "{$name}.{$field} title");
                $this->assertNotEmpty($property['description'] ?? '', "{$name}.{$field} description");
            }
        }
    }

    public function testTheRegistryResolvesAsanaVersionOne()
    {
        $registry = ConnectorRegistry::fromFile();

        $connector = $registry->get('asana', '1');

        $this->assertInstanceOf(AsanaConnector::class, $connector);
        $this->assertInstanceOf(RegistersWebhooks::class, $connector);
        $this->assertInstanceOf(WebhookHandshake::class, $connector);
        $this->assertInstanceOf(ParsesWebhookBatches::class, $connector);
        $description = $connector->describe();
        $this->assertSame(['token'], $description->secretFieldNames());
        $this->assertSame(['workspaceGid', 'projectGid', 'token'], array_keys($description->configFields()));
        $this->assertSame(['asana.task_added', 'asana.task_changed', 'asana.story_added'], array_map(function ($trigger) {
            return $trigger->eventType();
        }, $connector->triggers()));
        $this->assertSame(OperationLink::CREATES, $registry->operation('asana', '1', 'create_task')->link()->role());
        foreach (['update_task', 'move_to_section', 'add_comment', 'get_task'] as $name) {
            $link = $registry->operation('asana', '1', $name)->link();
            $this->assertTrue($link->isTargets(), $name);
            $this->assertSame('asana.task', $link->remoteType(), $name);
        }
        $get = $registry->operation('asana', '1', 'get_task');
        $this->assertSame(SideEffectClass::EXTERNAL_READ, $get->sideEffect());
        $this->assertNotNull($get->sampleOutput());
        $this->assertTrue($registry->operation('asana', '1', 'move_to_section')->declaresOutcome('no_section'));
    }

    public function testDeclaresTheTokensRateLimitAndItsBucket()
    {
        $connector = $this->connector([]);

        $limit = $connector->limits()->rateLimit();

        $this->assertSame([150, 60], [$limit->calls(), $limit->windowSeconds()]);
        $key = $connector->rateLimitKey($this->connection());
        $this->assertStringStartsWith('asana-token:', $key);
        $this->assertStringNotContainsString(self::TOKEN, $key);
        $this->assertSame($key, $connector->rateLimitKey($this->connection(['projectGid' => ''])));
        $this->assertNotSame($key, $connector->rateLimitKey($this->connection(['token' => 'another'])));
        $this->assertNull($connector->rateLimitKey($this->connection(['token' => ''])));
    }

    public function testCreatesATaskInTheDefaultProjectWithTheBearerToken()
    {
        $connector = $this->connector([$this->recorded(201, 'task_created')]);

        $result = $connector->execute('create_task', ['name' => 'Fix the login redirect', 'description' => 'D', 'due' => '2026-12-31'], $this->context());

        $this->assertSame(
            ['remoteId' => self::TASK, 'remoteUrl' => 'https://app.asana.com/0/1209876543210000/1209876543210001'],
            $result->output()
        );
        [$request] = $this->requests();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('app.asana.com', $request->getUri()->getHost());
        $this->assertSame('/api/1.0/tasks', $request->getUri()->getPath());
        $this->assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        $this->assertSame(
            ['data' => ['name' => 'Fix the login redirect', 'projects' => [self::PROJECT], 'notes' => 'D', 'due_on' => '2026-12-31']],
            json_decode((string) $request->getBody(), true)
        );
    }

    public function testCreateUsesTheInputsProjectThenTheWorkspaceAndRefusesWithoutAny()
    {
        $this->connector([$this->recorded(201, 'task_created')])->execute('create_task', ['name' => 'N', 'projectGid' => '77', 'due' => '2026-12-31T12:00:00+02:00'], $this->context());
        $this->assertSame(
            ['name' => 'N', 'projects' => ['77'], 'due_at' => '2026-12-31T10:00:00.000Z'],
            json_decode((string) $this->requests()[0]->getBody(), true)['data']
        );

        $this->connector([$this->recorded(201, 'task_created')])->execute('create_task', ['name' => 'N'], $this->context(['projectGid' => '']));
        $this->assertSame(['name' => 'N', 'workspace' => self::WORKSPACE], json_decode((string) $this->requests()[0]->getBody(), true)['data']);

        $error = $this->failure(function () {
            $this->connector([])->execute('create_task', ['name' => 'N'], $this->context(['projectGid' => '', 'workspaceGid' => '']));
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testUpdatesTheLinkedTask()
    {
        $result = $this->connector([$this->recorded(200, 'task')])->execute('update_task', ['remoteId' => self::TASK, 'name' => 'New', 'due' => ''], $this->context());

        $this->assertSame(['remoteId' => self::TASK], $result->output());
        [$request] = $this->requests();
        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame('/api/1.0/tasks/' . self::TASK, $request->getUri()->getPath());
        $this->assertSame(['data' => ['name' => 'New', 'due_on' => null, 'due_at' => null]], json_decode((string) $request->getBody(), true));
    }

    public function testUpdateClearsTheNotesOnNull()
    {
        $this->connector([$this->recorded(200, 'task')])->execute('update_task', ['remoteId' => self::TASK, 'description' => null], $this->context());

        $this->assertSame(['data' => ['notes' => '']], json_decode((string) $this->requests()[0]->getBody(), true));
    }

    public function testMovesTheTaskToASectionByGid()
    {
        $result = $this->connector([$this->recorded(200, 'empty')])->execute('move_to_section', ['remoteId' => self::TASK, 'sectionGid' => self::DOING], $this->context());

        $this->assertSame(['remoteId' => self::TASK, 'sectionGid' => self::DOING], $result->output());
        [$request] = $this->requests();
        $this->assertSame('/api/1.0/sections/' . self::DOING . '/addTask', $request->getUri()->getPath());
        $this->assertSame(['data' => ['task' => self::TASK]], json_decode((string) $request->getBody(), true));
    }

    public function testMovesTheTaskToASectionByNameInTheProject()
    {
        $connector = $this->connector([$this->recorded(200, 'sections'), $this->recorded(200, 'empty')]);

        $result = $connector->execute('move_to_section', ['remoteId' => self::TASK, 'sectionName' => 'doing'], $this->context());

        $this->assertSame(['remoteId' => self::TASK, 'sectionGid' => self::DOING], $result->output());
        [$sections, $move] = $this->requests();
        $this->assertSame('/api/1.0/projects/' . self::PROJECT . '/sections', $sections->getUri()->getPath());
        $this->assertSame('POST', $move->getMethod());
        $this->assertSame('/api/1.0/sections/' . self::DOING . '/addTask', $move->getUri()->getPath());
    }

    public function testASectionNameNoSectionHasIsTheNoSectionOutcome()
    {
        $result = $this->connector([$this->recorded(200, 'sections')])->execute('move_to_section', ['remoteId' => self::TASK, 'sectionName' => 'Blocked'], $this->context());

        $this->assertSame('no_section', $result->businessOutcome());
        $this->assertSame(['To do', 'Doing', 'Done'], $result->output()['available']);
        $this->assertCount(1, $this->requests(), 'nothing is moved');
    }

    public function testMoveNeedsExactlyOneOfSectionGidAndName()
    {
        foreach ([[], ['sectionGid' => self::DOING, 'sectionName' => 'Doing']] as $input) {
            $error = $this->failure(function () use ($input) {
                $this->connector([])->execute('move_to_section', ['remoteId' => self::TASK] + $input, $this->context());
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        }
    }

    public function testCommentsOnTheTask()
    {
        $result = $this->connector([$this->recorded(201, 'story')])->execute('add_comment', ['remoteId' => self::TASK, 'text' => 'On it'], $this->context());

        $this->assertSame(['id' => '1209876543210050', 'remoteId' => self::TASK], $result->output());
        [$request] = $this->requests();
        $this->assertSame('/api/1.0/tasks/' . self::TASK . '/stories', $request->getUri()->getPath());
        $this->assertSame(['data' => ['text' => 'On it']], json_decode((string) $request->getBody(), true));
    }

    public function testReadsTheTaskAsPlainValues()
    {
        $result = $this->connector([$this->recorded(200, 'task')])->execute('get_task', ['remoteId' => self::TASK], $this->context());

        $this->assertSame([
            'id' => self::TASK,
            'name' => 'Fix the login redirect',
            'notes' => 'Users land on a blank page after signing in.',
            'completed' => false,
            'due' => '2026-12-31',
            'url' => 'https://app.asana.com/0/1209876543210000/1209876543210001',
            'sectionGids' => [self::TODO],
        ], $result->output());
        $this->assertSame('GET', $this->requests()[0]->getMethod());
    }

    public function testPreviewsMatchWhatExecuteSendsAndMaskTheToken()
    {
        $cases = [
            ['create_task', ['name' => 'N'], $this->recorded(201, 'task_created')],
            ['update_task', ['remoteId' => self::TASK, 'name' => 'N'], $this->recorded(200, 'task')],
            ['add_comment', ['remoteId' => self::TASK, 'text' => 'T'], $this->recorded(201, 'story')],
            ['get_task', ['remoteId' => self::TASK], $this->recorded(200, 'task')],
            ['move_to_section', ['remoteId' => self::TASK, 'sectionGid' => self::DOING], $this->recorded(200, 'empty')],
        ];
        foreach ($cases as [$operation, $input, $response]) {
            $this->connector([$response])->execute($operation, $input, $this->context());
            $sent = $this->requests()[0];

            $preview = $this->connector([])->preview($operation, $input, $this->context());

            $this->assertSame([], $this->requests(), "{$operation} previews without a call");
            $this->assertSame($sent->getMethod(), $preview->method(), $operation);
            $this->assertSame((string) $sent->getUri(), $preview->url(), $operation);
            $this->assertSame(json_decode((string) $sent->getBody(), true), $preview->body(), $operation);
            $serialized = json_encode($preview->toArray());
            $this->assertStringNotContainsString(self::TOKEN, $serialized, $operation);
            $this->assertStringContainsString(LogRedactor::MASK, $serialized, $operation);
        }
        $move = $this->connector([])->preview('move_to_section', ['remoteId' => self::TASK, 'sectionName' => 'Done'], $this->context());
        $this->assertSame('POST', $move->method());
        $this->assertStringContainsString('found', rawurldecode($move->url()));
    }

    public function testInvalidInputIsNonRetryableAndSendsNothing()
    {
        $cases = [
            ['create_task', []],
            ['create_task', ['name' => '']],
            ['create_task', ['name' => 'N', 'projectGid' => 'not-a-gid']],
            ['create_task', ['name' => 'N', 'due' => 'someday']],
            ['update_task', ['remoteId' => self::TASK]],
            ['update_task', ['name' => 'N']],
            ['update_task', ['remoteId' => '../users/me', 'name' => 'N']],
            ['add_comment', ['remoteId' => self::TASK, 'text' => ' ']],
            ['get_task', ['remoteId' => 5]],
            ['delete_task', ['remoteId' => self::TASK]],
        ];
        foreach ($cases as [$operation, $input]) {
            $error = $this->failure(function () use ($operation, $input) {
                $this->connector([])->execute($operation, $input, $this->context());
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass(), $operation . json_encode($input));
            $this->assertSame([], $this->requests());
        }
    }

    public function testClassesFailures()
    {
        $json = ['Content-Type' => 'application/json'];
        $cases = [
            '429 with Retry-After' => [new Response(429, ['Retry-After' => '30'] + $json, self::body('error')), JobError::RATE_LIMITED, '30'],
            '429 without it' => [new Response(429, $json, self::body('error')), JobError::RATE_LIMITED, '60'],
            '401' => [new Response(401, $json, self::body('error')), JobError::NEEDS_ATTENTION, null],
            '403' => [new Response(403, $json, self::body('error')), JobError::NEEDS_ATTENTION, null],
            '400' => [new Response(400, $json, self::body('error')), JobError::NON_RETRYABLE, null],
            '404' => [new Response(404, $json, self::body('error')), JobError::NON_RETRYABLE, null],
            '503 error page' => [new Response(503, [], '<html>down</html>'), JobError::RETRYABLE, null],
        ];
        foreach ($cases as $name => [$response, $class, $wait]) {
            $error = $this->failure(function () use ($response) {
                $this->connector([$response])->execute('add_comment', ['remoteId' => self::TASK, 'text' => 'T'], $this->context());
            });
            $this->assertSame($class, $error->errorClass(), $name);
            $this->assertSame($wait, $error->retryAfter(), $name);
        }
        $error = $this->failure(function () {
            $this->connector([new Response(400, [], self::body('error'))])->execute('create_task', ['name' => 'N'], $this->context());
        });
        $this->assertStringContainsString('Unknown object', $error->getMessage());
    }

    public function testNetworkFailureIsRetryableAndNeverShowsTheToken()
    {
        $error = $this->failure(function () {
            $this->connector([new ConnectException('cURL error 28: Authorization: Bearer ' . self::TOKEN, new Request('GET', 'https://app.asana.com'))])
                ->execute('get_task', ['remoteId' => self::TASK], $this->context());
        });

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
        $this->assertStringNotContainsString(self::TOKEN, $error->getMessage());
    }

    public function testAConnectionWithoutATokenNeedsAttentionBeforeAnyCall()
    {
        $error = $this->failure(function () {
            $this->connector([])->execute('get_task', ['remoteId' => self::TASK], $this->context(['token' => '']));
        });

        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testTheConnectionTestReadsTheUserAndTheProject()
    {
        $result = $this->connector([$this->recorded(200, 'user'), $this->recorded(200, 'project')])->test($this->connection());

        $this->assertTrue($result->passed());
        $paths = array_map(function ($request) {
            return $request->getUri()->getPath();
        }, $this->requests());
        $this->assertSame(['/api/1.0/users/me', '/api/1.0/projects/' . self::PROJECT], $paths);
        foreach ($this->requests() as $request) {
            $this->assertSame('GET', $request->getMethod());
        }
    }

    public function testTheConnectionTestWithoutAProjectOnlyReadsTheUser()
    {
        $result = $this->connector([$this->recorded(200, 'user')])->test($this->connection(['projectGid' => '']));

        $this->assertTrue($result->passed());
        $this->assertCount(1, $this->requests());
    }

    public function testTheConnectionTestReportsRefusedCredentialsAndMissingObjects()
    {
        $refused = $this->connector([new Response(401, [], self::body('error'))])->test($this->connection());
        $this->assertFalse($refused->passed());
        $this->assertFalse($refused->credentialsValid());

        $missing = $this->connector([$this->recorded(200, 'user'), new Response(404, [], self::body('error'))])->test($this->connection());
        $this->assertFalse($missing->passed());
        $this->assertStringContainsString(self::PROJECT, $missing->message());

        $malformed = $this->connector([$this->recorded(200, 'user')])->test($this->connection(['projectGid' => 'roadmap']));
        $this->assertFalse($malformed->passed());
    }

    public function testTheConnectionTestThrowsWhenAsanaCouldNotBeAsked()
    {
        $error = $this->failure(function () {
            $this->connector([new Response(503, [], 'down')])->test($this->connection());
        });

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
    }

    public function testRegistersAWebhookOnTheProject()
    {
        $webhook = $this->connector([$this->recorded(201, 'webhook')])->registerWebhook($this->connection(), self::PROJECT, self::CALLBACK);

        $this->assertSame('1209876543210070', $webhook->id());
        [$request] = $this->requests();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/api/1.0/webhooks', $request->getUri()->getPath());
        $data = json_decode((string) $request->getBody(), true)['data'];
        $this->assertSame(self::CALLBACK, $data['target']);
        $this->assertSame(self::PROJECT, $data['resource']);
        $this->assertCount(3, $data['filters']);
    }

    public function testARefusedRegistrationNeverShowsTheCallbackUrl()
    {
        $body = json_encode(['errors' => [['message' => 'Could not reach ' . self::CALLBACK]]]);
        $error = $this->failure(function () use ($body) {
            $this->connector([new Response(400, [], $body)])->registerWebhook($this->connection(), self::PROJECT, self::CALLBACK);
        });

        $this->assertStringNotContainsString('hooksecret', $error->getMessage());
    }

    public function testRegistrationNeedsAProjectGid()
    {
        $error = $this->failure(function () {
            $this->connector([])->registerWebhook($this->connection(), 'roadmap', self::CALLBACK);
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testRemovesAWebhookAndKeepsTheStatusOfAMissingOne()
    {
        $connector = $this->connector([new Response(200, [], '{"data":{}}')]);
        $connector->removeWebhook($this->connection(), '1209876543210070');
        $this->assertSame('DELETE', $this->requests()[0]->getMethod());
        $this->assertSame('/api/1.0/webhooks/1209876543210070', $this->requests()[0]->getUri()->getPath());

        $error = $this->failure(function () {
            $this->connector([new Response(404, [], self::body('error'))])->removeWebhook($this->connection(), '1209876543210070');
        });
        $this->assertSame(404, $error->httpStatus());
    }

    public function testTheHandshakeEchoesTheSecretAndHandsItBackToStore()
    {
        $request = new WebhookRequest(['X-Hook-Secret' => self::SECRET], '{}');

        $reply = $this->connector([])->handshake($request, new WebhookContext($this->connection(), [], 'w1'));

        $this->assertSame(200, $reply->status());
        $this->assertSame(['X-Hook-Secret' => self::SECRET], $reply->headers());
        $this->assertSame(self::SECRET, $reply->secret());
    }

    public function testAnOrdinaryDeliveryIsNoHandshake()
    {
        $reply = $this->connector([])->handshake($this->delivery(self::body('webhook_events')), $this->registered());

        $this->assertNull($reply);
    }

    public function testAnUnusableHandshakeSecretIsRefused()
    {
        $error = $this->failure(function () {
            $this->connector([])->handshake(new WebhookRequest(['X-Hook-Secret' => '  '], '{}'), new WebhookContext($this->connection()));
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
    }

    public function testVerifiesASignedDeliveryAndRefusesTheRest()
    {
        $connector = $this->connector([]);
        $body = self::body('webhook_events');
        $context = $this->registered();

        $this->assertTrue($connector->verifyWebhook($this->delivery($body), $context));
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['secret' => 'other']), $context), 'another secret');
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['signature' => '']), $context));
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['body' => $body . ' ']), $context), 'a changed body');
        $this->assertFalse($connector->verifyWebhook($this->delivery($body), $this->registered(null)), 'no handshake secret');
        $this->assertFalse($connector->verifyWebhook($this->delivery($body), new WebhookContext($this->connection())), 'no registration');
        $this->assertFalse($connector->verifyWebhook($this->delivery($body), new WebhookContext($this->connection(), [], 'w1')), 'an unknown registration');
    }

    public function testSplitsABatchIntoOneEventPerChange()
    {
        $events = $this->connector([])->parseWebhookBatch($this->delivery(self::body('webhook_events')), $this->connection());

        $this->assertSame(
            ['asana.task_added', 'asana.task_changed', 'asana.story_added', 'asana.task_removed'],
            array_map(function ($event) {
                return $event->eventType();
            }, $events)
        );
        foreach ($events as $event) {
            $this->assertSame('asana.task', $event->remoteType());
            $this->assertSame(self::TASK, $event->remoteId());
        }
        $this->assertSame('comment_added', $events[2]->payload()['resource']['resource_subtype']);
        $ids = array_map(function ($event) {
            return $event->deliveryId();
        }, $events);
        $this->assertCount(4, array_unique($ids));
        $again = $this->connector([])->parseWebhookBatch($this->delivery(self::body('webhook_events')), $this->connection());
        $this->assertSame($ids, array_map(function ($event) {
            return $event->deliveryId();
        }, $again), 'delivery ids are stable across redeliveries');
    }

    public function testAHeartbeatHasNoEventsAndAProjectEventNamesNoTask()
    {
        $connector = $this->connector([]);
        $this->assertSame([], $connector->parseWebhookBatch($this->delivery('{"events":[]}'), $this->connection()));

        $body = json_encode(['events' => [['action' => 'changed', 'resource' => ['gid' => '5', 'resource_type' => 'project']]]]);
        [$event] = $connector->parseWebhookBatch($this->delivery($body), $this->connection());
        $this->assertSame('asana.project_changed', $event->eventType());
        $this->assertNull($event->remoteType());
        $this->assertNull($event->remoteId());
    }

    public function testAnUnreadableBatchIsNonRetryable()
    {
        $bodies = ['', 'not json', '[]', '{}', '{"events":"x"}', '{"events":{"a":1}}'];
        foreach ($bodies as $body) {
            $error = $this->failure(function () use ($body) {
                $this->connector([])->parseWebhookBatch($this->delivery($body), $this->connection());
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass(), $body);
        }
    }

    public function testAMalformedEventDoesNotLoseTheRestOfTheBatch()
    {
        $body = '{"events":[1,{"action":"added"},{"action":"added","resource":{"resource_type":"task","gid":"55"}}]}';
        $events = $this->connector([])->parseWebhookBatch($this->delivery($body), $this->connection());

        $this->assertCount(3, $events);
        $this->assertSame('asana.unknown', $events[0]->eventType());
        $this->assertSame('asana.unknown', $events[1]->eventType());
        $this->assertSame('asana.task_added', $events[2]->eventType());
        $this->assertSame('55', $events[2]->remoteId());
    }

    public function testASingleEventParseIsRefused()
    {
        $error = $this->failure(function () {
            $this->connector([])->parseWebhook($this->delivery(self::body('webhook_events')), $this->connection());
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
    }

    private function registered(?string $secret = self::SECRET): WebhookContext
    {
        return new WebhookContext($this->connection(), [new RegisteredWebhook('w1', self::PROJECT, self::CALLBACK, $secret)], 'w1');
    }

    private function delivery(string $body, array $overrides = []): WebhookRequest
    {
        $signature = $overrides['signature'] ?? AsanaWebhooks::signature($body, $overrides['secret'] ?? self::SECRET);

        return new WebhookRequest([
            'X-Hook-Signature' => $signature,
            'Content-Type' => 'application/json',
        ], $overrides['body'] ?? $body);
    }

    /**
     * A connector on a mock handler, with app.asana.com resolving to a public address.
     *
     * @param array $queue Responses or exceptions, in order
     * @return AsanaConnector
     */
    private function connector(array $queue): AsanaConnector
    {
        $this->history = [];
        $handler = Middleware::history($this->history)(new MockHandler($queue));
        $resolver = new class implements HostResolver {
            public function resolve(string $host): array
            {
                return $host === 'app.asana.com' ? ['151.101.1.1'] : [];
            }
        };

        return new AsanaConnector(new GuardedHttpClient(new DestinationPolicy(), $resolver, new HttpLimits(), $handler, new Di()));
    }

    private function connection(array $overrides = []): ConnectorConnection
    {
        $values = array_merge([
            'workspaceGid' => self::WORKSPACE,
            'projectGid' => self::PROJECT,
            'token' => self::TOKEN,
        ], $overrides);
        $secrets = array_intersect_key($values, ['token' => true]);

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
