<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Connectors\Monday\MondayConnector;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\Http\DestinationPolicy;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\Http\HostResolver;
use Gaia\Libraries\Integrations\Http\HttpLimits;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\RegistersWebhooks;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookHandshake;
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
 * The monday.com connector against recorded monday.com responses (fixtures/monday), with no live calls: the five
 * operations, links, masked previews, the error classes (GraphQL errors answered with status 200 included), the
 * read-only connection test, webhook registration, the challenge handshake and unsigned deliveries (Integrations D-023).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class MondayConnectorTest extends TestCase
{
    const FIXTURES = __DIR__ . '/fixtures/monday/';
    const TOKEN = 'eyJhbGciOi.monday-token_1/2345:abcdef';
    const ITEM = '1234567890';
    const BOARD = '1234567000';
    const CALLBACK = 'https://gaia.example.com/api/v1/integrationhook?connection=c1&secret=hooksecret&webhook=w1';

    /**
     * Requests the mock handler received.
     *
     * @var array
     */
    private $history = [];

    public function testTheRegistryResolvesMondayVersionOne()
    {
        $registry = ConnectorRegistry::fromFile();

        $connector = $registry->get('monday', '1');

        $this->assertInstanceOf(MondayConnector::class, $connector);
        $this->assertInstanceOf(RegistersWebhooks::class, $connector);
        $this->assertInstanceOf(WebhookHandshake::class, $connector);
        $description = $connector->describe();
        $this->assertSame(['token'], $description->secretFieldNames());
        $this->assertSame(['boardId', 'statusColumnId', 'token'], array_keys($description->configFields()));
        $this->assertSame(
            ['monday.create_pulse', 'monday.update_column_value', 'monday.change_status_column_value', 'monday.create_update'],
            array_map(function ($trigger) {
                return $trigger->eventType();
            }, $connector->triggers())
        );
        $this->assertSame(OperationLink::CREATES, $registry->operation('monday', '1', 'create_item')->link()->role());
        foreach (['update_item', 'set_status', 'add_update', 'get_item'] as $name) {
            $link = $registry->operation('monday', '1', $name)->link();
            $this->assertTrue($link->isTargets(), $name);
            $this->assertSame('monday.item', $link->remoteType(), $name);
        }
        $get = $registry->operation('monday', '1', 'get_item');
        $this->assertSame(SideEffectClass::EXTERNAL_READ, $get->sideEffect());
        $this->assertNotNull($get->sampleOutput());
    }

    public function testDeclaresTheTokensRateLimitAndItsBucket()
    {
        $connector = $this->connector([]);

        $limit = $connector->limits()->rateLimit();

        $this->assertSame(60, $limit->windowSeconds());
        $key = $connector->rateLimitKey($this->connection());
        $this->assertStringStartsWith('monday-token:', $key);
        $this->assertStringNotContainsString(self::TOKEN, $key);
        $this->assertSame($key, $connector->rateLimitKey($this->connection(['boardId' => ''])));
        $this->assertNotSame($key, $connector->rateLimitKey($this->connection(['token' => 'another'])));
        $this->assertNull($connector->rateLimitKey($this->connection(['token' => ''])));
    }

    public function testCreatesAnItemOnTheDefaultBoardWithTheTokenAsTheAuthorizationHeader()
    {
        $connector = $this->connector([$this->recorded(200, 'item_created')]);

        $result = $connector->execute('create_item', [
            'name' => 'Fix the login redirect',
            'groupId' => 'topics',
            'columnValues' => ['status' => ['label' => 'Working on it']],
        ], $this->context());

        $this->assertSame(
            ['remoteId' => self::ITEM, 'remoteUrl' => 'https://example.monday.com/boards/1234567000/pulses/1234567890'],
            $result->output()
        );
        [$request] = $this->requests();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('api.monday.com', $request->getUri()->getHost());
        $this->assertSame('/v2', $request->getUri()->getPath());
        $this->assertSame(self::TOKEN, $request->getHeaderLine('Authorization'));
        $this->assertNotSame('', $request->getHeaderLine('API-Version'));
        $body = json_decode((string) $request->getBody(), true);
        $this->assertStringContainsString('create_item', $body['query']);
        $this->assertSame(
            [
                'board' => self::BOARD,
                'name' => 'Fix the login redirect',
                'group' => 'topics',
                'values' => '{"status":{"label":"Working on it"}}',
            ],
            $body['variables']
        );
        $this->assertStringNotContainsString('Fix the login redirect', $body['query'], 'values travel as variables');
    }

    public function testCreateUsesTheInputsBoardAndRefusesWithoutAny()
    {
        $this->connector([$this->recorded(200, 'item_created')])->execute('create_item', ['name' => 'N', 'boardId' => '77'], $this->context());
        $this->assertSame('77', json_decode((string) $this->requests()[0]->getBody(), true)['variables']['board']);

        $error = $this->failure(function () {
            $this->connector([])->execute('create_item', ['name' => 'N'], $this->context(['boardId' => '']));
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testUpdatesTheLinkedItemsColumnsAndName()
    {
        $connector = $this->connector([$this->recorded(200, 'item_changed')]);

        $result = $connector->execute('update_item', [
            'remoteId' => self::ITEM,
            'name' => 'Renamed',
            'columnValues' => ['date4' => ['date' => '2026-12-31']],
        ], $this->context());

        $this->assertSame(['remoteId' => self::ITEM], $result->output());
        $body = json_decode((string) $this->requests()[0]->getBody(), true);
        $this->assertStringContainsString('change_multiple_column_values', $body['query']);
        $this->assertSame(self::ITEM, $body['variables']['item']);
        $this->assertSame(self::BOARD, $body['variables']['board']);
        $this->assertSame(['date4' => ['date' => '2026-12-31'], 'name' => 'Renamed'], json_decode($body['variables']['values'], true));
    }

    public function testUpdateNeedsSomethingToChange()
    {
        $error = $this->failure(function () {
            $this->connector([])->execute('update_item', ['remoteId' => self::ITEM], $this->context());
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testSetsTheStatusLabelInTheConnectionsStatusColumn()
    {
        $connector = $this->connector([$this->recorded(200, 'item_changed')]);

        $result = $connector->execute('set_status', ['remoteId' => self::ITEM, 'status' => 'Done'], $this->context());

        $this->assertSame(['remoteId' => self::ITEM, 'status' => 'Done'], $result->output());
        $values = json_decode(json_decode((string) $this->requests()[0]->getBody(), true)['variables']['values'], true);
        $this->assertSame(['status' => ['label' => 'Done']], $values);
    }

    public function testSetStatusUsesTheInputsColumnAndNeedsOne()
    {
        $this->connector([$this->recorded(200, 'item_changed')])
            ->execute('set_status', ['remoteId' => self::ITEM, 'status' => 'Done', 'columnId' => 'color_1'], $this->context(['statusColumnId' => '']));
        $values = json_decode(json_decode((string) $this->requests()[0]->getBody(), true)['variables']['values'], true);
        $this->assertSame(['color_1' => ['label' => 'Done']], $values);

        $error = $this->failure(function () {
            $this->connector([])->execute('set_status', ['remoteId' => self::ITEM, 'status' => 'Done'], $this->context(['statusColumnId' => '']));
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
    }

    public function testAddsAnUpdateToTheItem()
    {
        $connector = $this->connector([$this->recorded(200, 'update_created')]);

        $result = $connector->execute('add_update', ['remoteId' => self::ITEM, 'text' => 'Looks good'], $this->context());

        $this->assertSame(['id' => '5550001', 'remoteId' => self::ITEM], $result->output());
        $body = json_decode((string) $this->requests()[0]->getBody(), true);
        $this->assertSame(['item' => self::ITEM, 'body' => 'Looks good'], $body['variables']);
    }

    public function testReadsTheItemAsPlainValues()
    {
        $connector = $this->connector([$this->recorded(200, 'item')]);

        $result = $connector->execute('get_item', ['remoteId' => self::ITEM], $this->context());

        $output = $result->output();
        $this->assertSame(self::ITEM, $output['id']);
        $this->assertSame('Fix the login redirect', $output['name']);
        $this->assertSame('active', $output['state']);
        $this->assertSame(self::BOARD, $output['boardId']);
        $this->assertSame('topics', $output['groupId']);
        $this->assertSame(['status' => 'Working on it', 'date4' => '2026-12-31'], (array) $output['columnValues']);
        $this->assertSame(['ids' => [self::ITEM]], json_decode((string) $this->requests()[0]->getBody(), true)['variables']);
    }

    public function testAnItemThatIsNotThereIsNonRetryable()
    {
        $error = $this->failure(function () {
            $this->connector([$this->recorded(200, 'item_empty')])->execute('get_item', ['remoteId' => self::ITEM], $this->context());
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
    }

    public function testPreviewsMatchWhatExecuteSendsAndMaskTheToken()
    {
        $connector = $this->connector([$this->recorded(200, 'item_changed')]);
        $input = ['remoteId' => self::ITEM, 'status' => 'Done'];

        $preview = $connector->preview('set_status', $input, $this->context())->toArray();
        $connector->execute('set_status', $input, $this->context());

        $sent = json_decode((string) $this->requests()[0]->getBody(), true);
        $this->assertSame('POST', $preview['method']);
        $this->assertSame('https://api.monday.com/v2', $preview['url']);
        $this->assertEquals($sent, json_decode(json_encode($preview['body']), true));
        $this->assertStringNotContainsString(self::TOKEN, json_encode($preview));
    }

    public function testInvalidInputIsNonRetryableAndSendsNothing()
    {
        $cases = [
            'create_item' => [
                'no name' => [[]],
                'empty name' => [['name' => ' ']],
                'bad board' => [['name' => 'N', 'boardId' => 'abc']],
                'bad group' => [['name' => 'N', 'groupId' => 'a b']],
                'a list of column values' => [['name' => 'N', 'columnValues' => ['a', 'b']]],
                'a bad column id' => [['name' => 'N', 'columnValues' => ['a b' => 1]]],
            ],
            'update_item' => ['no item' => [['name' => 'N']], 'a bad item id' => [['remoteId' => '12x', 'name' => 'N']]],
            'set_status' => ['no status' => [['remoteId' => self::ITEM]]],
            'add_update' => ['no text' => [['remoteId' => self::ITEM]], 'blank text' => [['remoteId' => self::ITEM, 'text' => ' ']]],
            'get_item' => ['no item' => [[]]],
            'nonsense' => ['unknown operation' => [[]]],
        ];
        foreach ($cases as $operation => $inputs) {
            foreach ($inputs as $name => [$input]) {
                $error = $this->failure(function () use ($operation, $input) {
                    $this->connector([])->execute($operation, $input, $this->context());
                });
                $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass(), "{$operation}: {$name}");
            }
        }
        $this->assertSame([], $this->requests());
    }

    public function testClassesGraphqlErrorsAnsweredWithStatus200()
    {
        $json = ['Content-Type' => 'application/json'];
        $cases = [
            'complexity budget waits for retry_in_seconds' => [new Response(200, $json, self::body('error_complexity')), JobError::RATE_LIMITED, '23'],
            'unauthorized' => [new Response(200, $json, self::body('error_unauthorized')), JobError::NEEDS_ATTENTION, null],
            'a bad column value' => [new Response(200, $json, self::body('error_column')), JobError::NON_RETRYABLE, null],
            'flat error_message' => [new Response(200, $json, self::body('error_flat')), JobError::NON_RETRYABLE, null],
            '429 with Retry-After' => [new Response(429, ['Retry-After' => '30'] + $json, '{}'), JobError::RATE_LIMITED, '30'],
            '429 without it' => [new Response(429, $json, '{}'), JobError::RATE_LIMITED, '60'],
            '401' => [new Response(401, $json, self::body('error_flat')), JobError::NEEDS_ATTENTION, null],
            '403' => [new Response(403, $json, '{}'), JobError::NEEDS_ATTENTION, null],
            '503 with an errors body' => [new Response(503, $json, self::body('error_column')), JobError::RETRYABLE, null],
            'errors as a string' => [new Response(200, $json, '{"errors":"Not Authenticated"}'), JobError::NON_RETRYABLE, null],
            'errors as an object' => [new Response(200, $json, '{"errors":{"message":"x"}}'), JobError::NON_RETRYABLE, null],
            '503 error page' => [new Response(503, [], '<html>down</html>'), JobError::RETRYABLE, null],
        ];
        foreach ($cases as $name => [$response, $class, $wait]) {
            $error = $this->failure(function () use ($response) {
                $this->connector([$response])->execute('add_update', ['remoteId' => self::ITEM, 'text' => 'T'], $this->context());
            });
            $this->assertSame($class, $error->errorClass(), $name);
            $this->assertSame($wait, $error->retryAfter(), $name);
        }
        $error = $this->failure(function () {
            $this->connector([$this->recorded(200, 'error_column')])->execute('add_update', ['remoteId' => self::ITEM, 'text' => 'T'], $this->context());
        });
        $this->assertStringContainsString('Column value for status is invalid', $error->getMessage());
    }

    public function testATokenWithWhitespaceIsTrimmedForTheHeaderAndTheBucket()
    {
        $this->connector([$this->recorded(200, 'item')])->execute('get_item', ['remoteId' => self::ITEM], $this->context(['token' => self::TOKEN . "\n"]));
        $this->assertSame(self::TOKEN, $this->requests()[0]->getHeaderLine('Authorization'));

        $connector = $this->connector([]);
        $this->assertSame(
            $connector->rateLimitKey($this->connection()),
            $connector->rateLimitKey($this->connection(['token' => self::TOKEN . ' ']))
        );
    }

    public function testAnAnswerThatIsNotJsonIsNonRetryable()
    {
        $error = $this->failure(function () {
            $this->connector([new Response(200, [], 'not json')])->execute('get_item', ['remoteId' => self::ITEM], $this->context());
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
    }

    public function testNetworkFailureIsRetryableAndNeverShowsTheToken()
    {
        $error = $this->failure(function () {
            $this->connector([new ConnectException('cURL error 28: Authorization: ' . self::TOKEN, new Request('POST', 'https://api.monday.com'))])
                ->execute('get_item', ['remoteId' => self::ITEM], $this->context());
        });

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
        $this->assertStringNotContainsString(self::TOKEN, $error->getMessage());
    }

    public function testAConnectionWithoutATokenNeedsAttentionBeforeAnyCall()
    {
        $error = $this->failure(function () {
            $this->connector([])->execute('get_item', ['remoteId' => self::ITEM], $this->context(['token' => '']));
        });

        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testTheConnectionTestReadsTheUserAndTheBoard()
    {
        $connector = $this->connector([$this->recorded(200, 'me'), $this->recorded(200, 'board')]);

        $result = $connector->test($this->connection());

        $this->assertTrue($result->passed());
        $queries = array_map(function ($request) {
            return json_decode((string) $request->getBody(), true)['query'];
        }, $this->requests());
        $this->assertCount(2, $queries);
        foreach ($queries as $query) {
            $this->assertStringStartsNotWith('mutation', trim($query));
        }
    }

    public function testTheConnectionTestWithoutABoardOnlyReadsTheUser()
    {
        $result = $this->connector([$this->recorded(200, 'me')])->test($this->connection(['boardId' => '', 'statusColumnId' => '']));

        $this->assertTrue($result->passed());
        $this->assertCount(1, $this->requests());
    }

    public function testTheConnectionTestReportsRefusedCredentialsAndMissingObjects()
    {
        $cases = [
            'refused token' => [[$this->recorded(200, 'error_unauthorized')], []],
            'flat refusal' => [[$this->recorded(401, 'error_flat')], []],
            'no such board' => [[$this->recorded(200, 'me'), $this->recorded(200, 'board_empty')], []],
            'no such status column' => [[$this->recorded(200, 'me'), $this->recorded(200, 'board')], ['statusColumnId' => 'nope']],
            'a board id that is not digits' => [[$this->recorded(200, 'me')], ['boardId' => 'board-1']],
        ];
        foreach ($cases as $name => [$queue, $overrides]) {
            $result = $this->connector($queue)->test($this->connection($overrides));
            $this->assertFalse($result->passed(), $name);
        }
    }

    public function testTheConnectionTestThrowsWhenMondayCouldNotBeAsked()
    {
        $error = $this->failure(function () {
            $this->connector([$this->recorded(200, 'error_complexity')])->test($this->connection());
        });

        $this->assertSame(JobError::RATE_LIMITED, $error->errorClass());
    }

    public function testRegistersOneWebhookPerEventOnTheBoard()
    {
        $connector = $this->connector([
            $this->webhookCreated('7001'),
            $this->webhookCreated('7002'),
            $this->webhookCreated('7003'),
            $this->webhookCreated('7004'),
        ]);

        $remote = $connector->registerWebhook($this->connection(), self::BOARD, self::CALLBACK);

        $this->assertSame('7001,7002,7003,7004', $remote->id());
        $variables = array_map(function ($request) {
            return json_decode((string) $request->getBody(), true)['variables'];
        }, $this->requests());
        $this->assertSame(
            ['create_pulse', 'update_column_value', 'change_status_column_value', 'create_update'],
            array_column($variables, 'event')
        );
        $this->assertSame([self::CALLBACK], array_values(array_unique(array_column($variables, 'url'))));
        $this->assertSame([self::BOARD], array_values(array_unique(array_column($variables, 'board'))));
    }

    public function testAFailedRegistrationRemovesTheWebhooksAlreadyMadeAndNeverShowsTheCallbackUrl()
    {
        $connector = $this->connector([
            $this->webhookCreated('7001'),
            $this->webhookCreated('7002'),
            new Response(200, [], '{"errors":[{"message":"Invalid url ' . self::CALLBACK . '","extensions":{"code":"InvalidArgumentException"}}]}'),
            $this->recorded(200, 'webhook_deleted'),
            $this->recorded(200, 'webhook_deleted'),
        ]);

        $error = $this->failure(function () use ($connector) {
            $connector->registerWebhook($this->connection(), self::BOARD, self::CALLBACK);
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertStringNotContainsString('hooksecret', $error->getMessage());
        $deleted = array_slice($this->requests(), 3);
        $this->assertSame(['7001', '7002'], array_map(function ($request) {
            return json_decode((string) $request->getBody(), true)['variables']['id'];
        }, $deleted));
    }

    public function testRegistrationNeedsABoardId()
    {
        $error = $this->failure(function () {
            $this->connector([])->registerWebhook($this->connection(), 'my-board', self::CALLBACK);
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testRemovesEveryWebhookOfARegistrationAndThrowsTheFirstFailureAfterTryingAll()
    {
        $this->connector([$this->recorded(200, 'webhook_deleted'), $this->recorded(200, 'webhook_deleted')])
            ->removeWebhook($this->connection(), '7001,7002');
        $this->assertCount(2, $this->requests());

        $connector = $this->connector([$this->recorded(200, 'error_column'), $this->recorded(200, 'webhook_deleted')]);
        $error = $this->failure(function () use ($connector) {
            $connector->removeWebhook($this->connection(), '7001,7002');
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertCount(2, $this->requests(), 'the second was still removed');

        $this->connector([new Response(200, ['Content-Type' => 'application/json'], '{"errors":[{"message":"Webhook not found"}]}'), $this->recorded(200, 'webhook_deleted')])
            ->removeWebhook($this->connection(), '7001,7002');
        $this->assertCount(2, $this->requests(), 'a webhook monday.com already dropped is gone, not a failure');

        $error = $this->failure(function () {
            $this->connector([])->removeWebhook($this->connection(), '7001,abc');
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testTheChallengeIsEchoedAsJsonAndNothingIsStored()
    {
        $reply = $this->connector([])->handshake(new WebhookRequest([], self::body('challenge')), new WebhookContext($this->connection()));

        $this->assertSame(200, $reply->status());
        $this->assertSame(['Content-Type' => 'application/json'], $reply->headers());
        $this->assertSame(json_decode(self::body('challenge'), true), json_decode($reply->body(), true));
        $this->assertNull($reply->secret());
    }

    public function testAnOrdinaryDeliveryIsNoHandshake()
    {
        $reply = $this->connector([])->handshake(new WebhookRequest([], self::body('delivery_create_pulse')), new WebhookContext($this->connection()));

        $this->assertNull($reply);
    }

    public function testAnUnusableChallengeIsRefused()
    {
        foreach (['{"challenge":""}', '{"challenge":123}', '{"challenge":"' . str_repeat('a', 2001) . '"}'] as $body) {
            $error = $this->failure(function () use ($body) {
                $this->connector([])->handshake(new WebhookRequest([], $body), new WebhookContext($this->connection()));
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        }
    }

    public function testAcceptsADeliveryThatReachedItBecauseBoardWebhooksAreUnsigned()
    {
        $request = new WebhookRequest([], self::body('delivery_create_pulse'));

        $this->assertTrue($this->connector([])->verifyWebhook($request, new WebhookContext($this->connection())));
    }

    public function testParsesTheDeliveriesOfEachDeclaredEvent()
    {
        $connector = $this->connector([]);
        $cases = [
            'delivery_create_pulse' => ['a1b2c3d4e5f6', 'monday.create_pulse'],
            'delivery_update_column' => ['b2c3d4e5f6a7', 'monday.update_column_value'],
            'delivery_create_update' => ['c3d4e5f6a7b8', 'monday.create_update'],
        ];
        foreach ($cases as $fixture => [$uuid, $type]) {
            $event = $connector->parseWebhook(new WebhookRequest([], self::body($fixture)), $this->connection());

            $this->assertSame($uuid, $event->deliveryId(), $fixture);
            $this->assertSame($type, $event->eventType(), $fixture);
            $this->assertSame('monday.item', $event->remoteType(), $fixture);
            $this->assertSame(self::ITEM, $event->remoteId(), $fixture);
            $this->assertSame(json_decode(self::body($fixture), true), $event->payload(), $fixture);
        }
    }

    public function testAnEventOfAnotherKindHasNoItemAndAnUndeclaredType()
    {
        $event = $this->connector([])->parseWebhook(new WebhookRequest([], self::body('delivery_other')), $this->connection());

        $this->assertSame('monday.create_column', $event->eventType());
        $this->assertNull($event->remoteType());
        $this->assertNull($event->remoteId());
    }

    public function testAnUnreadableDeliveryIsNonRetryable()
    {
        $bodies = ['', 'not json', '[]', '{"event":"x"}', '{"event":{"type":"create_pulse"}}', '{"event":{"triggerUuid":"u"}}'];
        foreach ($bodies as $body) {
            $error = $this->failure(function () use ($body) {
                $this->connector([])->parseWebhook(new WebhookRequest([], $body), $this->connection());
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass(), var_export($body, true));
        }
    }

    private function webhookCreated(string $id): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], '{"data":{"create_webhook":{"id":"' . $id . '"}}}');
    }

    public function testListsTheGroupsOfTheBoard()
    {
        $connector = $this->connector([$this->recorded(200, 'board_choices')]);

        $options = $connector->fieldOptions($this->connection(), 'create_item', 'groupId', []);

        $this->assertSame([['topics', 'To do'], ['group_two', 'Done']], $this->pairs($options));
        $body = json_decode((string) $this->requests()[0]->getBody(), true);
        $this->assertSame([self::BOARD], $body['variables']['ids']);
    }

    public function testListsTheStatusColumnsOfTheBoard()
    {
        $connector = $this->connector([$this->recorded(200, 'board_choices')]);

        $options = $connector->fieldOptions($this->connection(), 'set_status', 'columnId', []);

        $this->assertSame([['status', 'Status'], ['priority', 'Priority']], $this->pairs($options));
    }

    public function testListsTheLabelsOfTheColumnInContext()
    {
        $connector = $this->connector([$this->recorded(200, 'board_choices')]);

        $options = $connector->fieldOptions($this->connection(), 'set_status', 'status', ['columnId' => 'priority']);

        $this->assertSame([['High', 'High'], ['Low', 'Low']], $this->pairs($options));
    }

    public function testTheLabelsFallBackToTheConnectionsStatusColumn()
    {
        $connector = $this->connector([$this->recorded(200, 'board_choices'), $this->recorded(200, 'board_choices')]);

        $empty = $connector->fieldOptions($this->connection(), 'set_status', 'status', ['columnId' => '']);
        $none = $connector->fieldOptions($this->connection(), 'set_status', 'status', []);

        $expected = [['Working on it', 'Working on it'], ['Done', 'Done'], ['Stuck', 'Stuck']];
        $this->assertSame($expected, $this->pairs($empty));
        $this->assertSame($expected, $this->pairs($none));
    }

    public function testNoStatusColumnOrANonStatusColumnHasNoLabels()
    {
        $connector = $this->connector([$this->recorded(200, 'board_choices'), $this->recorded(200, 'board_choices')]);

        $this->assertSame([], $connector->fieldOptions($this->connection(['statusColumnId' => '']), 'set_status', 'status', []));
        $this->assertSame([], $connector->fieldOptions($this->connection(), 'set_status', 'status', ['columnId' => 'date4']));
    }

    public function testChoicesNeedABoard()
    {
        $connector = $this->connector([]);

        $error = $this->failure(function () use ($connector) {
            $connector->fieldOptions($this->connection(['boardId' => '']), 'create_item', 'groupId', []);
        });

        $this->assertSame([], $this->requests());
        $this->assertStringContainsString('No monday.com board', $error->getMessage());
    }

    public function testAMissingBoardAndAnUnknownFieldAreRefused()
    {
        $connector = $this->connector([$this->recorded(200, 'board_empty')]);

        $missing = $this->failure(function () use ($connector) {
            $connector->fieldOptions($this->connection(), 'create_item', 'groupId', []);
        });
        $unknown = $this->failure(function () use ($connector) {
            $connector->fieldOptions($this->connection(), 'create_item', 'name', []);
        });

        $this->assertStringContainsString('not found', $missing->getMessage());
        $this->assertStringContainsString('no choices', $unknown->getMessage());
    }

    public function testReadingTheBoardFailsWithTheRemotesErrorClass()
    {
        $connector = $this->connector([$this->recorded(200, 'error_unauthorized')]);

        $error = $this->failure(function () use ($connector) {
            $connector->fieldOptions($this->connection(), 'create_item', 'groupId', []);
        });

        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());
    }

    public function testTheOperationsMarkTheirChoicesAndDescribeTheirInputs()
    {
        $registry = ConnectorRegistry::fromFile();

        $create = $registry->operation('monday', '1', 'create_item');
        $status = $registry->operation('monday', '1', 'set_status');
        $this->assertSame(['groupId' => []], $create->optionFields());
        $this->assertSame(['columnId' => [], 'status' => ['columnId']], $status->optionFields());
        foreach ((new MondayConnector())->operations() as $descriptor) {
            foreach ($descriptor->inputSchema()['properties'] as $name => $property) {
                $this->assertArrayHasKey('title', $property, "{$descriptor->name()}.{$name}");
                $this->assertArrayHasKey('description', $property, "{$descriptor->name()}.{$name}");
            }
        }
    }

    /**
     * @param \Gaia\Libraries\Integrations\FieldOption[] $options
     */
    private function pairs(array $options): array
    {
        return array_map(function ($option) {
            return [$option->value(), $option->label()];
        }, $options);
    }

    /**
     * A connector on a mock handler, with api.monday.com resolving to a public address.
     *
     * @param array $queue Responses or exceptions, in order
     * @return MondayConnector
     */
    private function connector(array $queue): MondayConnector
    {
        $this->history = [];
        $handler = Middleware::history($this->history)(new MockHandler($queue));
        $resolver = new class implements HostResolver {
            public function resolve(string $host): array
            {
                return $host === 'api.monday.com' ? ['52.17.1.1'] : [];
            }
        };

        return new MondayConnector(new GuardedHttpClient(new DestinationPolicy(), $resolver, new HttpLimits(), $handler, new Di()));
    }

    private function connection(array $overrides = []): ConnectorConnection
    {
        $values = array_merge([
            'boardId' => self::BOARD,
            'statusColumnId' => 'status',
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
