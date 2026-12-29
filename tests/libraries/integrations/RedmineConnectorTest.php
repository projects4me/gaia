<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Connectors\Redmine\RedmineConnector;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\Http\DestinationPolicy;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\Http\HostResolver;
use Gaia\Libraries\Integrations\Http\HttpLimits;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\RegistersWebhooks;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Workflows\SideEffectClass;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Phalcon\Di\Di;
use PHPUnit\Framework\TestCase;

/**
 * The Redmine connector against recorded Redmine responses (fixtures/redmine), with no live calls: the five
 * operations, links, masked previews, the error classes, the read-only connection test and the absence of webhooks
 * (Integrations D-024).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RedmineConnectorTest extends TestCase
{
    const FIXTURES = __DIR__ . '/fixtures/redmine/';
    const KEY = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';
    const BASE = 'https://redmine.example.com';
    const ISSUE = '1234';

    /**
     * Requests the mock handler received.
     *
     * @var array
     */
    private $history = [];

    public function testTheRegistryResolvesRedmineVersionOneWithoutWebhooks()
    {
        $registry = ConnectorRegistry::fromFile();

        $connector = $registry->get('redmine', '1');

        $this->assertInstanceOf(RedmineConnector::class, $connector);
        $this->assertNotInstanceOf(RegistersWebhooks::class, $connector);
        $description = $connector->describe();
        $this->assertSame(['apiKey'], $description->secretFieldNames());
        $this->assertSame(['baseUrl', 'projectIdentifier', 'apiKey'], array_keys($description->configFields()));
        $this->assertSame([], $connector->triggers());
        $this->assertSame(OperationLink::CREATES, $registry->operation('redmine', '1', 'create_issue')->link()->role());
        foreach (['update_issue', 'set_status', 'add_note', 'get_issue'] as $name) {
            $link = $registry->operation('redmine', '1', $name)->link();
            $this->assertTrue($link->isTargets(), $name);
            $this->assertSame('redmine.issue', $link->remoteType(), $name);
        }
        $get = $registry->operation('redmine', '1', 'get_issue');
        $this->assertSame(SideEffectClass::EXTERNAL_READ, $get->sideEffect());
        $this->assertNotNull($get->sampleOutput());
    }

    public function testNoDeliveryIsVerifiedOrParsed()
    {
        $connector = $this->connector([]);
        $request = new WebhookRequest([], "{}");

        $this->assertFalse($connector->verifyWebhook($request, new WebhookContext($this->connection(), [])));
        $error = $this->failure(function () use ($connector, $request) {
            $connector->parseWebhook($request, $this->connection());
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
    }

    public function testDeclaresTheKeysBucketAndNeverHoldsTheKey()
    {
        $connector = $this->connector([]);

        $key = $connector->rateLimitKey($this->connection());

        $this->assertStringStartsWith('redmine-key:', $key);
        $this->assertStringNotContainsString(self::KEY, $key);
        $this->assertNotSame($key, $connector->rateLimitKey($this->connection(['apiKey' => 'another'])));
        $this->assertNull($connector->rateLimitKey($this->connection(['apiKey' => ''])));
    }

    public function testCreatesAnIssueInTheDefaultProjectAndLinksIt()
    {
        $connector = $this->connector([$this->recorded(201, 'issue_created')]);

        $result = $connector->execute('create_issue', [
            'subject' => 'Fix the login redirect',
            'description' => 'Drops the query string.',
            'trackerId' => '1',
            'assigneeId' => 5,
            'dueDate' => '2026-12-31',
        ], $this->context());

        $this->assertSame(['remoteId' => self::ISSUE, 'remoteUrl' => self::BASE . '/issues/1234'], $result->output());
        [$request] = $this->requests();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('redmine.example.com', $request->getUri()->getHost());
        $this->assertSame('/issues.json', $request->getUri()->getPath());
        $this->assertSame(self::KEY, $request->getHeaderLine('X-Redmine-API-Key'));
        $this->assertSame(
            ['issue' => [
                'project_id' => 'website',
                'subject' => 'Fix the login redirect',
                'description' => 'Drops the query string.',
                'assigned_to_id' => 5,
                'due_date' => '2026-12-31',
                'tracker_id' => 1,
            ]],
            json_decode((string) $request->getBody(), true)
        );
    }

    public function testCreateUsesTheInputsProjectAndRefusesWithoutAny()
    {
        $this->connector([$this->recorded(201, 'issue_created')])->execute('create_issue', ['subject' => 'S', 'project' => '7'], $this->context());
        $this->assertSame('7', json_decode((string) $this->requests()[0]->getBody(), true)['issue']['project_id']);

        $error = $this->failure(function () {
            $this->connector([])->execute('create_issue', ['subject' => 'S'], $this->context(['projectIdentifier' => '']));
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testBlankInputProjectAndPaddedConfigFallBackToTheDefaultProject()
    {
        $this->connector([$this->recorded(201, 'issue_created')])->execute('create_issue', ['subject' => 'S', 'project' => ' '], $this->context(['projectIdentifier' => ' website ']));

        $this->assertSame('website', json_decode((string) $this->requests()[0]->getBody(), true)['issue']['project_id']);
    }

    public function testAPaddedApiKeyIsTrimmedInTheHeader()
    {
        $this->connector([$this->recorded(200, 'issue')])->execute('get_issue', ['remoteId' => self::ISSUE], $this->context(['apiKey' => self::KEY . "\n"]));

        $this->assertSame(self::KEY, $this->requests()[0]->getHeaderLine('X-Redmine-API-Key'));
    }

    public function testAnAnswerWithoutAnIssueOrStatusListIsNonRetryable()
    {
        foreach ([['get_issue', ['remoteId' => self::ISSUE]], ['set_status', ['remoteId' => self::ISSUE, 'status' => 'Closed']]] as [$operation, $input]) {
            $error = $this->failure(function () use ($operation, $input) {
                $this->connector([new Response(200, ['Content-Type' => 'application/json'], '{}')])->execute($operation, $input, $this->context());
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        }
    }

    public function testUpdatesTheLinkedIssue()
    {
        $connector = $this->connector([new Response(204)]);

        $result = $connector->execute('update_issue', ['remoteId' => self::ISSUE, 'subject' => 'Renamed', 'dueDate' => null], $this->context());

        $this->assertSame(['remoteId' => self::ISSUE], $result->output());
        [$request] = $this->requests();
        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame('/issues/1234.json', $request->getUri()->getPath());
        $this->assertSame(['issue' => ['subject' => 'Renamed', 'due_date' => null]], json_decode((string) $request->getBody(), true));
    }

    public function testSetsTheStatusFoundByNameCaseInsensitively()
    {
        $connector = $this->connector([$this->recorded(200, 'statuses'), new Response(204)]);

        $result = $connector->execute('set_status', ['remoteId' => self::ISSUE, 'status' => 'closed'], $this->context());

        $this->assertSame(['remoteId' => self::ISSUE, 'statusId' => '5'], $result->output());
        [$lookup, $put] = $this->requests();
        $this->assertSame('/issue_statuses.json', $lookup->getUri()->getPath());
        $this->assertSame(['issue' => ['status_id' => 5]], json_decode((string) $put->getBody(), true));
    }

    public function testAnUnknownStatusNameIsABusinessOutcomeListingTheStatuses()
    {
        $connector = $this->connector([$this->recorded(200, 'statuses')]);

        $result = $connector->execute('set_status', ['remoteId' => self::ISSUE, 'status' => 'Archived'], $this->context());

        $this->assertSame('no_status', $result->businessOutcome());
        $this->assertSame(['New', 'In Progress', 'Closed'], $result->output()['available']);
        $this->assertCount(1, $this->requests());
    }

    public function testSetStatusByIdSkipsTheLookup()
    {
        $this->connector([new Response(204)])->execute('set_status', ['remoteId' => self::ISSUE, 'statusId' => '2'], $this->context());

        $this->assertCount(1, $this->requests());
        $this->assertSame(['issue' => ['status_id' => 2]], json_decode((string) $this->requests()[0]->getBody(), true));
    }

    public function testAddsANoteToTheIssue()
    {
        $connector = $this->connector([new Response(204)]);

        $result = $connector->execute('add_note', ['remoteId' => self::ISSUE, 'text' => 'Deployed.', 'private' => true], $this->context());

        $this->assertSame(['remoteId' => self::ISSUE], $result->output());
        $this->assertSame(['issue' => ['notes' => 'Deployed.', 'private_notes' => true]], json_decode((string) $this->requests()[0]->getBody(), true));
    }

    public function testReadsTheIssue()
    {
        $connector = $this->connector([$this->recorded(200, 'issue')]);

        $result = $connector->execute('get_issue', ['remoteId' => self::ISSUE], $this->context());

        $this->assertSame([
            'id' => '1234',
            'subject' => 'Fix the login redirect',
            'description' => 'The redirect drops the query string.',
            'status' => 'In Progress',
            'statusId' => '2',
            'project' => 'Website',
            'assignee' => 'Alex Doe',
            'dueDate' => '2026-12-31',
            'url' => self::BASE . '/issues/1234',
        ], $result->output());
        $this->assertSame('GET', $this->requests()[0]->getMethod());
    }

    public function testPreviewsMatchWhatExecuteSendsAndMaskTheKey()
    {
        $connector = $this->connector([new Response(204)]);
        $input = ['remoteId' => self::ISSUE, 'text' => 'Deployed.'];

        $preview = $connector->preview('add_note', $input, $this->context())->toArray();
        $connector->execute('add_note', $input, $this->context());

        $sent = json_decode((string) $this->requests()[0]->getBody(), true);
        $this->assertSame('PUT', $preview['method']);
        $this->assertSame(self::BASE . '/issues/1234.json', $preview['url']);
        $this->assertEquals($sent, json_decode(json_encode($preview['body']), true));
        $this->assertStringNotContainsString(self::KEY, json_encode($preview));
    }

    public function testInvalidInputIsNonRetryableAndSendsNothing()
    {
        $cases = [
            ['create_issue', ['subject' => ' ']],
            ['create_issue', ['subject' => 'S', 'project' => 'Bad Project']],
            ['create_issue', ['subject' => 'S', 'dueDate' => '2026-13-40']],
            ['create_issue', ['subject' => 'S', 'trackerId' => 'x']],
            ['update_issue', ['remoteId' => self::ISSUE]],
            ['update_issue', ['remoteId' => 'abc', 'subject' => 'S']],
            ['set_status', ['remoteId' => self::ISSUE]],
            ['set_status', ['remoteId' => self::ISSUE, 'status' => 'A', 'statusId' => '1']],
            ['add_note', ['remoteId' => self::ISSUE, 'text' => '']],
            ['get_issue', []],
            ['no_such_operation', []],
        ];
        foreach ($cases as $i => [$operation, $input]) {
            $error = $this->failure(function () use ($operation, $input) {
                $this->connector([])->execute($operation, $input, $this->context());
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass(), "case {$i}");
            $this->assertSame([], $this->requests(), "case {$i}");
        }
    }

    public function testAValidationErrorIsNonRetryableWithRedminesMessages()
    {
        $error = $this->failure(function () {
            $this->connector([$this->recorded(422, 'error_validation')])->execute('create_issue', ['subject' => 'S'], $this->context());
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame(422, $error->httpStatus());
        $this->assertStringContainsString('Subject cannot be blank', $error->getMessage());
        $this->assertStringContainsString('Tracker is invalid', $error->getMessage());
    }

    public function testErrorStatusesAreClassed()
    {
        $classes = [401 => JobError::NEEDS_ATTENTION, 403 => JobError::NEEDS_ATTENTION, 404 => JobError::NON_RETRYABLE, 500 => JobError::RETRYABLE];
        foreach ($classes as $status => $class) {
            $error = $this->failure(function () use ($status) {
                $this->connector([$this->recorded($status, 'error_auth')])->execute('get_issue', ['remoteId' => self::ISSUE], $this->context());
            });
            $this->assertSame($class, $error->errorClass(), (string) $status);
        }

        $error = $this->failure(function () {
            $this->connector([new Response(429, ['Retry-After' => '7'], '')])->execute('get_issue', ['remoteId' => self::ISSUE], $this->context());
        });
        $this->assertSame(JobError::RATE_LIMITED, $error->errorClass());
        $this->assertSame('7', $error->retryAfter());
    }

    public function testNetworkFailureIsRetryableAndNeverShowsTheKey()
    {
        $error = $this->failure(function () {
            $this->connector([new ConnectException('cURL error 28: X-Redmine-API-Key: ' . self::KEY, new Request('GET', self::BASE))])
                ->execute('get_issue', ['remoteId' => self::ISSUE], $this->context());
        });

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
        $this->assertStringNotContainsString(self::KEY, $error->getMessage());
    }

    public function testABlockedHostIsRefusedNotRetryable()
    {
        $error = $this->failure(function () {
            $this->connector([])->execute('get_issue', ['remoteId' => self::ISSUE], $this->context(['baseUrl' => 'https://internal.example.com']));
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testAConnectionWithoutAKeyOrAValidBaseUrlNeedsAttentionBeforeAnyCall()
    {
        foreach ([['apiKey' => ''], ['baseUrl' => 'http://redmine.example.com'], ['baseUrl' => 'https://user:pw@redmine.example.com'], ['baseUrl' => '']] as $override) {
            $error = $this->failure(function () use ($override) {
                $this->connector([])->execute('get_issue', ['remoteId' => self::ISSUE], $this->context($override));
            });
            $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass(), json_encode($override));
            $this->assertSame([], $this->requests());
        }
    }

    public function testABaseUrlMayCarryAPathAndATrailingSlash()
    {
        $this->connector([$this->recorded(200, 'issue')])->execute('get_issue', ['remoteId' => self::ISSUE], $this->context(['baseUrl' => 'https://Redmine.example.com/tracker/']));

        $this->assertSame('/tracker/issues/1234.json', $this->requests()[0]->getUri()->getPath());
    }

    public function testTheConnectionTestReadsTheUserAndTheProject()
    {
        $result = $this->connector([$this->recorded(200, 'user'), $this->recorded(200, 'project')])->test($this->connection());

        $this->assertTrue($result->passed());
        $paths = array_map(function ($request) {
            return $request->getMethod() . ' ' . $request->getUri()->getPath();
        }, $this->requests());
        $this->assertSame(['GET /users/current.json', 'GET /projects/website.json'], $paths);
    }

    public function testTheConnectionTestReportsBadCredentialsAndAMissingProject()
    {
        $result = $this->connector([$this->recorded(401, 'error_auth')])->test($this->connection());
        $this->assertFalse($result->passed());

        $result = $this->connector([$this->recorded(200, 'user'), $this->recorded(404, 'error_auth')])->test($this->connection());
        $this->assertFalse($result->passed());
        $this->assertStringContainsString('website', $result->message());

        $result = $this->connector([])->test($this->connection(['baseUrl' => 'http://x.example.com']));
        $this->assertFalse($result->passed());
        $this->assertSame([], $this->requests());
    }

    public function testTheMarkedFieldsOfTheOperationsOfferTheInstancesChoices()
    {
        $registry = ConnectorRegistry::fromFile();

        $this->assertSame(['project' => [], 'trackerId' => ['project']], $registry->operation('redmine', '1', 'create_issue')->optionFields());
        $this->assertSame(['statusId' => []], $registry->operation('redmine', '1', 'set_status')->optionFields());
        foreach (['create_issue', 'update_issue', 'set_status', 'add_note', 'get_issue'] as $name) {
            foreach ($registry->operation('redmine', '1', $name)->inputSchema()['properties'] as $field => $property) {
                $this->assertNotEmpty($property['title'] ?? '', "{$name}.{$field} needs a title");
            }
        }
    }

    public function testListsTheProjectsByIdentifierAndFollowsThePaging()
    {
        $connector = $this->connector([$this->recorded(200, 'projects'), $this->recorded(200, 'projects_page2')]);

        $options = $connector->fieldOptions($this->connection(), 'create_issue', 'project', []);

        $this->assertSame([['website', 'website — Website'], ['ops', 'ops'], ['mobile', 'mobile — Mobile app']], $this->pairs($options));
        $this->assertCount(2, $this->requests());
        $this->assertSame('/projects.json', $this->requests()[0]->getUri()->getPath());
        $this->assertStringContainsString('offset=2', $this->requests()[1]->getUri()->getQuery());
    }

    public function testListsTheTrackersOfTheProjectInContext()
    {
        $connector = $this->connector([$this->recorded(200, 'project_trackers')]);

        $options = $connector->fieldOptions($this->connection(), 'create_issue', 'trackerId', ['project' => 'ops']);

        $this->assertSame([['1', 'Bug'], ['2', 'Feature']], $this->pairs($options));
        $this->assertSame('/projects/ops.json', $this->requests()[0]->getUri()->getPath());
        $this->assertStringContainsString('include=trackers', $this->requests()[0]->getUri()->getQuery());
    }

    public function testTrackersFallBackToTheConnectionsProjectThenToTheInstancesTrackers()
    {
        $connector = $this->connector([$this->recorded(200, 'project_trackers')]);
        $connector->fieldOptions($this->connection(), 'create_issue', 'trackerId', []);
        $this->assertSame('/projects/website.json', $this->requests()[0]->getUri()->getPath());

        $connector = $this->connector([$this->recorded(200, 'trackers')]);
        $options = $connector->fieldOptions($this->connection(['projectIdentifier' => '']), 'create_issue', 'trackerId', []);
        $this->assertSame([['1', 'Bug'], ['2', 'Feature'], ['3', 'Support']], $this->pairs($options));
        $this->assertSame('/trackers.json', $this->requests()[0]->getUri()->getPath());
    }

    public function testABlankProjectInTheContextCountsAsNone()
    {
        $connector = $this->connector([$this->recorded(200, 'project_trackers')]);
        $connector->fieldOptions($this->connection(), 'create_issue', 'trackerId', ['project' => '  ']);
        $this->assertSame('/projects/website.json', $this->requests()[0]->getUri()->getPath());
    }

    public function testListsTheIssueStatusesById()
    {
        $connector = $this->connector([$this->recorded(200, 'statuses')]);

        $options = $connector->fieldOptions($this->connection(), 'set_status', 'statusId', []);

        $this->assertSame([['1', 'New'], ['2', 'In Progress'], ['5', 'Closed']], $this->pairs($options));
        $this->assertSame('/issue_statuses.json', $this->requests()[0]->getUri()->getPath());
    }

    public function testAFailedChoicesCallIsClassedLikeAnyOtherAndAnUnknownFieldIsRefused()
    {
        $error = $this->failure(function () {
            $this->connector([$this->recorded(401, 'error_auth')])->fieldOptions($this->connection(), 'set_status', 'statusId', []);
        });
        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());

        $error = $this->failure(function () {
            $this->connector([])->fieldOptions($this->connection(), 'create_issue', 'subject', []);
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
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

    public function testTheConnectionTestThrowsWhenRedmineCannotBeAsked()
    {
        $error = $this->failure(function () {
            $this->connector([$this->recorded(503, 'error_auth')])->test($this->connection());
        });

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
    }

    private function connector(array $queue): RedmineConnector
    {
        $this->history = [];
        $handler = Middleware::history($this->history)(new MockHandler($queue));
        $resolver = new class implements HostResolver {
            public function resolve(string $host): array
            {
                return $host === 'internal.example.com' ? ['10.0.0.5'] : ['52.17.1.1'];
            }
        };

        return new RedmineConnector(new GuardedHttpClient(new DestinationPolicy(), $resolver, new HttpLimits(), $handler, new Di()));
    }

    private function connection(array $overrides = []): ConnectorConnection
    {
        $values = array_merge([
            'baseUrl' => self::BASE,
            'projectIdentifier' => 'website',
            'apiKey' => self::KEY,
        ], $overrides);
        $secrets = array_intersect_key($values, ['apiKey' => true]);

        return new ConnectorConnection('connection-1', array_diff_key($values, $secrets), $secrets);
    }

    private function context(array $overrides = []): ExecutionContext
    {
        return new ExecutionContext($this->connection($overrides), 'key-1');
    }

    private function recorded(int $status, string $fixture): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) file_get_contents(self::FIXTURES . $fixture . '.json'));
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
