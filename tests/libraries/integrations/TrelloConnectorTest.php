<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Connectors\Trello\TrelloConnector;
use Gaia\Libraries\Integrations\Connectors\Trello\TrelloWebhooks;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\Http\DestinationPolicy;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\Http\HostResolver;
use Gaia\Libraries\Integrations\Http\HttpLimits;
use Gaia\Libraries\Integrations\OperationLink;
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
 * The Trello connector against recorded Trello responses (fixtures/trello), with no live calls: the five operations,
 * links, masked previews (the key and token are query parameters), the error classes, the read-only connection test,
 * webhook registration and signed deliveries (Integrations D-021).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TrelloConnectorTest extends TestCase
{
    const FIXTURES = __DIR__ . '/fixtures/trello/';
    const KEY = 'trello-api-key-1234';
    const TOKEN = 'trello-token-5678';
    const CARD = '5f3a1c2b4d6e7f8091a2b3c4';
    const BOARD = '5f3a1c2b4d6e7f8091a2b3b0';
    const LIST = '5f3a1c2b4d6e7f8091a2b3c5';
    const DOING = '5f3a1c2b4d6e7f8091a2b3c6';
    const CALLBACK = 'https://gaia.example.com/api/v1/integrationhook?connection=c1&secret=hooksecret&webhook=w1';

    /**
     * Requests the mock handler received.
     *
     * @var array
     */
    private $history = [];

    public function testTheRegistryResolvesTrelloVersionOne()
    {
        $registry = ConnectorRegistry::fromFile();

        $connector = $registry->get('trello', '1');

        $this->assertInstanceOf(TrelloConnector::class, $connector);
        $this->assertInstanceOf(RegistersWebhooks::class, $connector);
        $this->assertInstanceOf(WebhookHandshake::class, $connector);
        $description = $connector->describe();
        $this->assertSame(['apiKey', 'token', 'appSecret'], $description->secretFieldNames());
        $this->assertSame(['boardId', 'listId', 'apiKey', 'token', 'appSecret'], array_keys($description->configFields()));
        $this->assertSame(['trello.card_created', 'trello.card_updated', 'trello.card_commented'], array_map(function ($trigger) {
            return $trigger->eventType();
        }, $connector->triggers()));
        $this->assertSame(OperationLink::CREATES, $registry->operation('trello', '1', 'create_card')->link()->role());
        foreach (['update_card', 'move_card', 'add_comment', 'get_card'] as $name) {
            $link = $registry->operation('trello', '1', $name)->link();
            $this->assertTrue($link->isTargets(), $name);
            $this->assertSame('trello.card', $link->remoteType(), $name);
        }
        $get = $registry->operation('trello', '1', 'get_card');
        $this->assertSame(SideEffectClass::EXTERNAL_READ, $get->sideEffect());
        $this->assertNotNull($get->sampleOutput());
        $this->assertTrue($registry->operation('trello', '1', 'move_card')->declaresOutcome('no_list'));
    }

    public function testDeclaresTheTokensRateLimitAndItsBucket()
    {
        $connector = $this->connector([]);

        $limit = $connector->limits()->rateLimit();

        $this->assertSame([100, 10], [$limit->calls(), $limit->windowSeconds()]);
        $key = $connector->rateLimitKey($this->connection());
        $this->assertStringStartsWith('trello-token:', $key);
        $this->assertStringNotContainsString(self::TOKEN, $key);
        $this->assertSame($key, $connector->rateLimitKey($this->connection(['boardId' => self::BOARD])));
        $this->assertNotSame($key, $connector->rateLimitKey($this->connection(['token' => 'another'])));
        $this->assertNull($connector->rateLimitKey($this->connection(['token' => ''])));
    }

    public function testCreatesACardInTheDefaultListWithTheCredentialsInTheQuery()
    {
        $connector = $this->connector([$this->recorded(200, 'card_created')]);

        $result = $connector->execute('create_card', ['name' => 'Fix the login redirect', 'description' => 'D', 'due' => '2026-12-31T12:00:00Z'], $this->context());

        $this->assertSame(['remoteId' => self::CARD, 'remoteUrl' => 'https://trello.com/c/AbCd1234'], $result->output());
        [$request] = $this->requests();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('api.trello.com', $request->getUri()->getHost());
        $this->assertSame('/1/cards', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        $this->assertSame(['key' => self::KEY, 'token' => self::TOKEN], $query);
        $this->assertSame(
            ['idList' => self::LIST, 'name' => 'Fix the login redirect', 'desc' => 'D', 'due' => '2026-12-31T12:00:00Z'],
            json_decode((string) $request->getBody(), true)
        );
    }

    public function testCreateUsesTheInputsListAndRefusesWithoutAny()
    {
        $this->connector([$this->recorded(200, 'card_created')])->execute('create_card', ['name' => 'N', 'listId' => self::DOING], $this->context());
        $this->assertSame(self::DOING, json_decode((string) $this->requests()[0]->getBody(), true)['idList']);

        $error = $this->failure(function () {
            $this->connector([])->execute('create_card', ['name' => 'N'], $this->context(['listId' => '']));
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testUpdatesTheLinkedCard()
    {
        $result = $this->connector([$this->recorded(200, 'card')])->execute('update_card', ['remoteId' => self::CARD, 'name' => 'New', 'due' => ''], $this->context());

        $this->assertSame(['remoteId' => self::CARD], $result->output());
        [$request] = $this->requests();
        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame('/1/cards/' . self::CARD, $request->getUri()->getPath());
        $this->assertSame(['name' => 'New', 'due' => null], json_decode((string) $request->getBody(), true));
    }

    public function testUpdateClearsTheDescriptionOnNull()
    {
        $this->connector([$this->recorded(200, 'card')])->execute('update_card', ['remoteId' => self::CARD, 'description' => null], $this->context());

        [$request] = $this->requests();
        $this->assertSame(['desc' => ''], json_decode((string) $request->getBody(), true));
    }

    public function testMovesTheCardToAListById()
    {
        $result = $this->connector([$this->recorded(200, 'card')])->execute('move_card', ['remoteId' => self::CARD, 'listId' => self::DOING], $this->context());

        $this->assertSame(['remoteId' => self::CARD, 'listId' => self::DOING], $result->output());
        $this->assertCount(1, $this->requests());
        $this->assertSame(['idList' => self::DOING], json_decode((string) $this->requests()[0]->getBody(), true));
    }

    public function testMovesTheCardToAListByNameOnItsBoard()
    {
        $connector = $this->connector([$this->recorded(200, 'card_board'), $this->recorded(200, 'lists'), $this->recorded(200, 'card')]);

        $result = $connector->execute('move_card', ['remoteId' => self::CARD, 'listName' => 'doing'], $this->context());

        $this->assertSame(['remoteId' => self::CARD, 'listId' => self::DOING], $result->output());
        [$board, $lists, $move] = $this->requests();
        $this->assertSame('/1/cards/' . self::CARD . '/board', $board->getUri()->getPath());
        $this->assertSame('/1/boards/' . self::BOARD . '/lists', $lists->getUri()->getPath());
        $this->assertSame('PUT', $move->getMethod());
        $this->assertSame(['idList' => self::DOING], json_decode((string) $move->getBody(), true));
    }

    public function testAListNameNoOpenListHasIsTheNoListOutcome()
    {
        $connector = $this->connector([$this->recorded(200, 'card_board'), $this->recorded(200, 'lists')]);

        $result = $connector->execute('move_card', ['remoteId' => self::CARD, 'listName' => 'Blocked'], $this->context());

        $this->assertSame('no_list', $result->businessOutcome());
        $this->assertSame(['To do', 'Doing', 'Done'], $result->output()['available']);
        $this->assertCount(2, $this->requests(), 'nothing is moved');
    }

    public function testOffersTheOpenListsOfTheDefaultBoardAsChoicesForTheListFields()
    {
        $connection = $this->connection(['boardId' => self::BOARD]);
        foreach ([['create_card', 'listId'], ['move_card', 'listId'], ['move_card', 'listName']] as [$operation, $field]) {
            $connector = $this->connector([$this->recorded(200, 'lists_with_closed')]);

            $options = $connector->fieldOptions($connection, $operation, $field, []);

            $values = $field === 'listName' ? ['To do', 'Doing'] : ['5f3a1c2b4d6e7f8091a2b3c5', self::DOING];
            $this->assertSame($values, array_map(function ($option) {
                return $option->value();
            }, $options), "{$operation} {$field}");
            $this->assertSame(['To do', 'Doing'], array_map(function ($option) {
                return $option->label();
            }, $options), 'closed lists are left out');
            $this->assertSame('/1/boards/' . self::BOARD . '/lists', $this->requests()[0]->getUri()->getPath());
        }
    }

    public function testListNamesAreTrimmedAndBlankOnesLeftOut()
    {
        $connector = $this->connector([$this->recorded(200, 'lists_padded_names')]);

        $options = $connector->fieldOptions($this->connection(['boardId' => self::BOARD]), 'move_card', 'listName', []);

        $this->assertCount(1, $options);
        $this->assertSame('Done', $options[0]->value());
        $this->assertSame('Done', $options[0]->label());
    }

    public function testTheListFieldsAreMarkedAndTheOperationsDescribeTheirInputs()
    {
        $operations = [];
        foreach ((new TrelloConnector())->operations() as $operation) {
            $operations[$operation->name()] = $operation;
        }

        $this->assertSame(['listId' => []], $operations['create_card']->optionFields());
        $this->assertSame(['listId' => [], 'listName' => []], $operations['move_card']->optionFields());
        foreach ($operations as $operation) {
            foreach ($operation->inputSchema()['properties'] as $field => $property) {
                $this->assertNotEmpty($property['title'] ?? '', "{$operation->name()} {$field} title");
                $this->assertNotEmpty($property['description'] ?? '', "{$operation->name()} {$field} description");
            }
        }
    }

    public function testListChoicesNeedTheDefaultBoardAndAKnownField()
    {
        $connector = $this->connector([]);
        $error = $this->failure(function () use ($connector) {
            $connector->fieldOptions($this->connection(), 'move_card', 'listId', []);
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $error = $this->failure(function () use ($connector) {
            $connector->fieldOptions($this->connection(['boardId' => self::BOARD]), 'update_card', 'name', []);
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertCount(0, $this->requests());
    }

    public function testRefusedListChoicesAreAConnectorError()
    {
        $connector = $this->connector([new Response(401, [], 'unauthorized')]);
        $error = $this->failure(function () use ($connector) {
            $connector->fieldOptions($this->connection(['boardId' => self::BOARD]), 'move_card', 'listId', []);
        });
        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());
    }

    public function testMoveNeedsAListIdOrName()
    {
        $error = $this->failure(function () {
            $this->connector([])->execute('move_card', ['remoteId' => self::CARD], $this->context());
        });
        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
    }

    public function testCommentsOnTheCard()
    {
        $result = $this->connector([$this->recorded(200, 'comment')])->execute('add_comment', ['remoteId' => self::CARD, 'text' => 'On it'], $this->context());

        $this->assertSame(['id' => '5f3a1c2b4d6e7f8091a2b3d1', 'remoteId' => self::CARD], $result->output());
        [$request] = $this->requests();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/1/cards/' . self::CARD . '/actions/comments', $request->getUri()->getPath());
        $this->assertSame(['text' => 'On it'], json_decode((string) $request->getBody(), true));
    }

    public function testReadsTheCardAsPlainValues()
    {
        $result = $this->connector([$this->recorded(200, 'card')])->execute('get_card', ['remoteId' => self::CARD], $this->context());

        $this->assertSame([
            'id' => self::CARD,
            'name' => 'Fix the login redirect',
            'description' => 'Users land on a blank page after signing in.',
            'listId' => self::LIST,
            'due' => '2026-12-31T12:00:00.000Z',
            'closed' => false,
            'url' => 'https://trello.com/c/AbCd1234',
            'labels' => ['bug'],
        ], $result->output());
        $this->assertSame('GET', $this->requests()[0]->getMethod());
    }

    public function testPreviewsMatchWhatExecuteSendsAndMaskTheKeyAndToken()
    {
        $cases = [
            ['create_card', ['name' => 'N'], $this->recorded(200, 'card_created')],
            ['update_card', ['remoteId' => self::CARD, 'name' => 'N'], $this->recorded(200, 'card')],
            ['add_comment', ['remoteId' => self::CARD, 'text' => 'T'], $this->recorded(200, 'comment')],
            ['get_card', ['remoteId' => self::CARD], $this->recorded(200, 'card')],
            ['move_card', ['remoteId' => self::CARD, 'listId' => self::DOING], $this->recorded(200, 'card')],
        ];
        foreach ($cases as [$operation, $input, $response]) {
            $this->connector([$response])->execute($operation, $input, $this->context());
            $sent = $this->requests()[0];

            $preview = $this->connector([])->preview($operation, $input, $this->context());

            $this->assertSame([], $this->requests(), "{$operation} previews without a call");
            $this->assertSame($sent->getMethod(), $preview->method(), $operation);
            $this->assertSame(
                preg_replace('/(key|token)=[^&]+/', '$1=' . LogRedactor::MASK, (string) $sent->getUri()),
                $preview->url(),
                $operation
            );
            $this->assertSame(json_decode((string) $sent->getBody(), true), $preview->body(), $operation);
            $serialized = json_encode($preview->toArray());
            $this->assertStringNotContainsString(self::KEY, $serialized, $operation);
            $this->assertStringNotContainsString(self::TOKEN, $serialized, $operation);
        }
        $move = $this->connector([])->preview('move_card', ['remoteId' => self::CARD, 'listName' => 'Done'], $this->context());
        $this->assertSame('PUT', $move->method());
        $this->assertStringContainsString('found when the call is made', $move->body()['idList']);
    }

    public function testInvalidInputIsNonRetryableAndSendsNothing()
    {
        $cases = [
            ['create_card', []],
            ['create_card', ['name' => '']],
            ['create_card', ['name' => 'N', 'listId' => 'not-an-id']],
            ['create_card', ['name' => 'N', 'due' => 'someday']],
            ['create_card', ['name' => 'N', 'due' => 'tomorrow']],
            ['move_card', ['remoteId' => self::CARD, 'listId' => self::DOING, 'listName' => 'Doing']],
            ['update_card', ['remoteId' => self::CARD]],
            ['update_card', ['name' => 'N']],
            ['update_card', ['remoteId' => '../members/me', 'name' => 'N']],
            ['add_comment', ['remoteId' => self::CARD, 'text' => ' ']],
            ['get_card', ['remoteId' => 5]],
            ['archive_card', ['remoteId' => self::CARD]],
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
        $cases = [
            '429 with Retry-After' => [new Response(429, ['Retry-After' => '3'], 'API_TOKEN_LIMIT_EXCEEDED'), JobError::RATE_LIMITED, '3'],
            '429 without it' => [new Response(429, [], 'API_TOKEN_LIMIT_EXCEEDED'), JobError::RATE_LIMITED, '10'],
            '401' => [new Response(401, [], 'invalid token'), JobError::NEEDS_ATTENTION, null],
            '403' => [new Response(403, [], 'unauthorized card permission requested'), JobError::NEEDS_ATTENTION, null],
            '400' => [new Response(400, [], 'invalid id'), JobError::NON_RETRYABLE, null],
            '404' => [new Response(404, [], 'The requested resource was not found.'), JobError::NON_RETRYABLE, null],
            '503 error page' => [new Response(503, [], '<html>down</html>'), JobError::RETRYABLE, null],
        ];
        foreach ($cases as $name => [$response, $class, $wait]) {
            $error = $this->failure(function () use ($response) {
                $this->connector([$response])->execute('add_comment', ['remoteId' => self::CARD, 'text' => 'T'], $this->context());
            });
            $this->assertSame($class, $error->errorClass(), $name);
            $this->assertSame($wait, $error->retryAfter(), $name);
        }
        $error = $this->failure(function () {
            $this->connector([new Response(400, [], 'invalid value for idList')])->execute('create_card', ['name' => 'N'], $this->context());
        });
        $this->assertStringContainsString('invalid value for idList', $error->getMessage());
    }

    public function testNetworkFailureIsRetryableAndNeverShowsTheCredentials()
    {
        $url = 'https://api.trello.com/1/cards?key=' . self::KEY . '&token=' . self::TOKEN;
        $error = $this->failure(function () use ($url) {
            $this->connector([new ConnectException("cURL error 7: could not connect to {$url}", new Request('POST', $url))])
                ->execute('create_card', ['name' => 'N'], $this->context());
        });

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
        $this->assertStringNotContainsString(self::KEY, $error->getMessage());
        $this->assertStringNotContainsString(self::TOKEN, $error->getMessage());
    }

    public function testAConnectionWithoutKeyOrTokenNeedsAttentionBeforeAnyCall()
    {
        foreach (['apiKey', 'token'] as $field) {
            $error = $this->failure(function () use ($field) {
                $this->connector([])->execute('get_card', ['remoteId' => self::CARD], $this->context([$field => '']));
            });
            $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass(), $field);
        }
        $this->assertSame([], $this->requests());
    }

    public function testTheConnectionTestReadsTheMemberTheBoardAndTheList()
    {
        $connector = $this->connector([$this->recorded(200, 'member'), $this->recorded(200, 'board'), $this->recorded(200, 'list')]);

        $result = $connector->test($this->connection(['boardId' => self::BOARD]));

        $this->assertTrue($result->passed());
        $paths = array_map(function ($request) {
            return $request->getUri()->getPath();
        }, $this->requests());
        $this->assertSame(['/1/members/me', '/1/boards/' . self::BOARD, '/1/lists/' . self::LIST], $paths);
        foreach ($this->requests() as $request) {
            $this->assertSame('GET', $request->getMethod());
        }
    }

    public function testTheConnectionTestWithoutDefaultsOnlyReadsTheMember()
    {
        $result = $this->connector([$this->recorded(200, 'member')])->test($this->connection(['listId' => '']));

        $this->assertTrue($result->passed());
        $this->assertCount(1, $this->requests());
    }

    public function testTheConnectionTestReportsRefusedCredentialsAndMissingObjects()
    {
        $refused = $this->connector([new Response(401, [], 'invalid token')])->test($this->connection());
        $this->assertFalse($refused->passed());
        $this->assertFalse($refused->credentialsValid());

        $missing = $this->connector([$this->recorded(200, 'member'), new Response(404, [], 'The requested resource was not found.')])
            ->test($this->connection(['boardId' => self::BOARD]));
        $this->assertFalse($missing->passed());
        $this->assertStringContainsString(self::BOARD, $missing->message());

        $malformed = $this->connector([$this->recorded(200, 'member')])->test($this->connection(['boardId' => 'roadmap']));
        $this->assertFalse($malformed->passed());
    }

    public function testTheConnectionTestThrowsWhenTrelloCouldNotBeAsked()
    {
        $error = $this->failure(function () {
            $this->connector([new Response(503, [], 'down')])->test($this->connection());
        });

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
    }

    public function testRegistersAWebhookOnTheBoard()
    {
        $connector = $this->connector([$this->recorded(200, 'webhook')]);

        $webhook = $connector->registerWebhook($this->connection(), self::BOARD, self::CALLBACK);

        $this->assertSame('5f3a1c2b4d6e7f8091a2b3e1', $webhook->id());
        [$request] = $this->requests();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/1/webhooks', $request->getUri()->getPath());
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame(self::CALLBACK, $body['callbackURL']);
        $this->assertSame(self::BOARD, $body['idModel']);
    }

    public function testARefusedRegistrationNeverShowsTheCallbackUrl()
    {
        $error = $this->failure(function () {
            $this->connector([new Response(400, [], 'URL ' . self::CALLBACK . ' did not return 200 to HEAD')])
                ->registerWebhook($this->connection(), self::BOARD, self::CALLBACK);
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertStringNotContainsString('hooksecret', $error->getMessage());
        $this->assertStringContainsString('did not return 200', $error->getMessage());
    }

    public function testRegistrationNeedsABoardId()
    {
        $error = $this->failure(function () {
            $this->connector([])->registerWebhook($this->connection(), 'roadmap', self::CALLBACK);
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertSame([], $this->requests());
    }

    public function testRemovesAWebhookAndKeepsTheStatusOfAMissingOne()
    {
        $this->connector([$this->recorded(200, 'webhook')])->removeWebhook($this->connection(), '5f3a1c2b4d6e7f8091a2b3e1');
        [$request] = $this->requests();
        $this->assertSame('DELETE', $request->getMethod());
        $this->assertSame('/1/webhooks/5f3a1c2b4d6e7f8091a2b3e1', $request->getUri()->getPath());

        $error = $this->failure(function () {
            $this->connector([new Response(404, [], 'The requested resource was not found.')])->removeWebhook($this->connection(), '5f3a1c2b4d6e7f8091a2b3e1');
        });
        $this->assertSame(404, $error->httpStatus(), 'the removal job counts a 404 as removed');
    }

    public function testTheHandshakeAnswersNothing()
    {
        $reply = $this->connector([])->handshake($this->delivery(self::body('webhook_card_created')), new WebhookContext($this->connection()));

        $this->assertNull($reply);
    }

    public function testVerifiesASignedDeliveryAndRefusesTheRest()
    {
        $connector = $this->connector([]);
        $body = self::body('webhook_card_created');
        $context = $this->registered();

        $this->assertTrue($connector->verifyWebhook($this->delivery($body), $context));
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['secret' => 'other']), $context), 'another secret');
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['callback' => self::CALLBACK . 'x']), $context), 'another callback URL');
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['signature' => '']), $context));
        $this->assertFalse($connector->verifyWebhook($this->delivery($body, ['body' => $body . ' ']), $context), 'a changed body');
        $this->assertFalse($connector->verifyWebhook($this->delivery($body), $this->registered(['appSecret' => ''])), 'no secret');
        $this->assertFalse($connector->verifyWebhook($this->delivery($body), new WebhookContext($this->connection())), 'no registration');
        $this->assertFalse($connector->verifyWebhook($this->delivery($body), new WebhookContext($this->connection(), [], 'w1')), 'an unknown registration');
    }

    public function testReadsTheDeliveryAndNamesItsCard()
    {
        $event = $this->connector([])->parseWebhook($this->delivery(self::body('webhook_card_created')), $this->connection());

        $this->assertSame('5f3a1c2b4d6e7f8091a2b3f1', $event->deliveryId());
        $this->assertSame('trello.card_created', $event->eventType());
        $this->assertSame('trello.card', $event->remoteType());
        $this->assertSame(self::CARD, $event->remoteId());
        $this->assertSame('Fix the login redirect', $event->payload()['action']['data']['card']['name']);
    }

    public function testMapsTheActionTypesAndNamesNoCardWithoutOne()
    {
        $connector = $this->connector([]);
        $types = ['updateCard' => 'trello.card_updated', 'commentCard' => 'trello.card_commented', 'addMemberToCard' => 'trello.add_member_to_card', 'x.y' => 'trello.x_y', '99' => 'trello.unknown'];
        foreach ($types as $type => $eventType) {
            $body = json_encode(['action' => ['id' => 'a1', 'type' => (string) $type, 'data' => ['board' => ['id' => 'b']]]]);
            $event = $connector->parseWebhook($this->delivery($body), $this->connection());
            $this->assertSame($eventType, $event->eventType(), $type);
            $this->assertNull($event->remoteType());
            $this->assertNull($event->remoteId());
        }
    }

    public function testADeliveryWithoutAnActionIdOrTypeIsUnreadable()
    {
        foreach (['', 'not json', '[]', '{"action":{"type":"createCard"}}', '{"action":{"id":"a1"}}', '{"model":{}}'] as $body) {
            $error = $this->failure(function () use ($body) {
                $this->connector([])->parseWebhook($this->delivery($body), $this->connection());
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass(), $body);
        }
    }

    private function registered(array $overrides = []): WebhookContext
    {
        return new WebhookContext($this->connection($overrides), [new RegisteredWebhook('w1', self::BOARD, self::CALLBACK)], 'w1');
    }

    private function delivery(string $body, array $overrides = []): WebhookRequest
    {
        $signature = $overrides['signature'] ?? TrelloWebhooks::signature($body, $overrides['callback'] ?? self::CALLBACK, $overrides['secret'] ?? 'appsecret');

        return new WebhookRequest([
            'X-Trello-Webhook' => $signature,
            'Content-Type' => 'application/json',
        ], $overrides['body'] ?? $body);
    }

    /**
     * A connector on a mock handler, with api.trello.com resolving to a public address.
     *
     * @param array $queue Responses or exceptions, in order
     * @return TrelloConnector
     */
    private function connector(array $queue): TrelloConnector
    {
        $this->history = [];
        $handler = Middleware::history($this->history)(new MockHandler($queue));
        $resolver = new class implements HostResolver {
            public function resolve(string $host): array
            {
                return $host === 'api.trello.com' ? ['104.192.136.1'] : [];
            }
        };

        return new TrelloConnector(new GuardedHttpClient(new DestinationPolicy(), $resolver, new HttpLimits(), $handler, new Di()));
    }

    private function connection(array $overrides = []): ConnectorConnection
    {
        $values = array_merge([
            'boardId' => '',
            'listId' => self::LIST,
            'apiKey' => self::KEY,
            'token' => self::TOKEN,
            'appSecret' => 'appsecret',
        ], $overrides);
        $secrets = array_intersect_key($values, array_flip(['apiKey', 'token', 'appSecret']));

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
