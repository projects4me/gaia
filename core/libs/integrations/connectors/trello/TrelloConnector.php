<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Trello;

use Gaia\Libraries\Integrations\ConfigField;
use Gaia\Libraries\Integrations\ConnectionTestResult;
use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorDescription;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\FieldOption;
use Gaia\Libraries\Integrations\HandshakeReply;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\OperationResult;
use Gaia\Libraries\Integrations\ProvidesFieldOptions;
use Gaia\Libraries\Integrations\RateLimit;
use Gaia\Libraries\Integrations\RateLimitScoped;
use Gaia\Libraries\Integrations\RegistersWebhooks;
use Gaia\Libraries\Integrations\RemoteWebhook;
use Gaia\Libraries\Integrations\RequestPreview;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookHandshake;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Workflows\SideEffectClass;

/**
 * The Trello connector, version 1 (Integrations D-021). A connection holds an API key, a token and the app secret
 * (secret fields) and, optionally, a default board and list. Calls go to https://api.trello.com/1 through the guarded
 * client, so an installation that sets an allowlist (INTEGRATIONS_HTTP_ALLOWED_HOSTS) must list api.trello.com. Trello
 * takes the key and token as query parameters: TrelloApi masks them in previews and in transport errors.
 *
 * Field choices (ProvidesFieldOptions, D-025): the open lists of the connection's default board for listId on
 * create_card and move_card and for listName on move_card.
 *
 * Operations: create_card (creates a trello.card), update_card, move_card, add_comment (each targets a trello.card)
 * and get_card (a read). test() reads the token's member (/members/me) and the default board and list, writing nothing.
 * Webhooks: the connector registers and removes them on a board (RegistersWebhooks), Trello's HEAD check is the
 * endpoint's (WebhookHandshake answers nothing), and TrelloWebhooks verifies and reads deliveries.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Trello
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TrelloConnector implements Connector, ProvidesFieldOptions, RateLimitScoped, RegistersWebhooks, WebhookHandshake
{
    public const KEY = 'trello';
    public const VERSION = '1';
    public const AUTH_API_KEY_TOKEN = 'api_key_token';

    public const FIELD_BOARD_ID = 'boardId';
    public const FIELD_LIST_ID = 'listId';
    public const FIELD_API_KEY = 'apiKey';
    public const FIELD_TOKEN = 'token';
    public const FIELD_APP_SECRET = 'appSecret';

    public const OP_CREATE_CARD = 'create_card';
    public const OP_UPDATE_CARD = 'update_card';
    public const OP_MOVE_CARD = 'move_card';
    public const OP_ADD_COMMENT = 'add_comment';
    public const OP_GET_CARD = 'get_card';

    /**
     * The inputs create_card and update_card pre-fill from an issue, read from the integration payload (Integrations
     * D-002, D-028). The list is site-specific and gets no default.
     */
    public const ISSUE_INPUT_DEFAULTS = [
        'name' => '{resource.subject}',
        'description' => '{resource.description}',
    ];

    private const CONCURRENCY_PER_CONNECTION = 2;

    /**
     * Trello allows 100 requests per 10 seconds for each token (and 300 per 10 seconds for each API key).
     */
    private const RATE_LIMIT_CALLS = 100;
    private const RATE_LIMIT_WINDOW_SECONDS = 10;
    private const RATE_LIMIT_BURST = 25;

    private ?GuardedHttpClient $http;
    private ?TrelloApi $api = null;
    private ?TrelloOperations $operations = null;
    private ?TrelloOperations $optionCalls = null;
    private ?TrelloWebhooks $webhooks = null;

    /**
     * The registry builds it with no arguments; tests pass a guarded client on a mock handler.
     *
     * @param GuardedHttpClient|null $http Defaults to GuardedHttpClient::fromConfig(), built on first use
     */
    public function __construct(?GuardedHttpClient $http = null)
    {
        $this->http = $http;
    }

    /**
     * {@inheritdoc}
     */
    public function describe(): ConnectorDescription
    {
        return new ConnectorDescription(self::KEY, 'Trello', self::VERSION, [self::AUTH_API_KEY_TOKEN], [
            new ConfigField(self::FIELD_BOARD_ID, 'Default board id', 'string', false),
            new ConfigField(self::FIELD_LIST_ID, 'Default list id', 'string', false),
            new ConfigField(self::FIELD_API_KEY, 'API key', 'string', true, true),
            new ConfigField(self::FIELD_TOKEN, 'Token', 'string', true, true),
            new ConfigField(self::FIELD_APP_SECRET, 'App secret (verifies webhooks)', 'string', false, true),
        ], ['read', 'write']);
    }

    /**
     * {@inheritdoc}
     */
    public function operations(): array
    {
        $remoteId = ['type' => 'string', 'title' => 'Card', 'description' => 'The Trello card id or short link; the link supplies it'];
        $name = ['type' => 'string', 'title' => 'Name', 'description' => 'The card name', 'minLength' => 1, 'maxLength' => 16384];
        $description = ['type' => 'string', 'title' => 'Description', 'description' => 'The card description', 'maxLength' => 16384];
        $due = ['type' => 'string', 'title' => 'Due date', 'description' => 'An ISO 8601 date-time; empty clears it'];
        $listId = ['type' => 'string', 'title' => 'List', 'description' => 'An open list; the choices are the lists of the connection\'s default board', 'x-options' => ['dependsOn' => []]];
        $cardLink = OperationLink::targets('trello.card');

        return [
            new OperationDescriptor(
                self::OP_CREATE_CARD,
                [
                    'type' => 'object',
                    'properties' => [
                        'listId' => ['type' => 'string', 'title' => 'List', 'description' => "Defaults to the connection's list id", 'x-options' => ['dependsOn' => []]],
                        'name' => $name,
                        'description' => $description,
                        'due' => $due,
                    ],
                    'required' => ['name'],
                ],
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => ['type' => 'string'], 'remoteUrl' => ['type' => 'string']],
                    'required' => ['remoteId', 'remoteUrl'],
                ],
                SideEffectClass::EXTERNAL_WRITE,
                [],
                false,
                null,
                OperationLink::creates('trello.card'),
                ['issue' => self::ISSUE_INPUT_DEFAULTS]
            ),
            new OperationDescriptor(
                self::OP_UPDATE_CARD,
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => $remoteId, 'name' => $name, 'description' => $description, 'due' => $due],
                ],
                ['type' => 'object', 'properties' => ['remoteId' => ['type' => 'string']], 'required' => ['remoteId']],
                SideEffectClass::EXTERNAL_WRITE,
                [],
                true,
                null,
                $cardLink,
                ['issue' => self::ISSUE_INPUT_DEFAULTS]
            ),
            new OperationDescriptor(
                self::OP_MOVE_CARD,
                [
                    'type' => 'object',
                    'properties' => [
                        'remoteId' => $remoteId,
                        'listId' => $listId,
                        'listName' => ['type' => 'string', 'title' => 'List name', 'description' => "The name of an open list on the card's board; used when no listId is given. The choices are the lists of the connection's default board", 'x-options' => ['dependsOn' => []]],
                    ],
                ],
                [
                    'type' => 'object',
                    'properties' => [
                        'remoteId' => ['type' => 'string'],
                        'listId' => ['type' => 'string'],
                        'listName' => ['type' => 'string'],
                        'available' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['remoteId'],
                ],
                SideEffectClass::EXTERNAL_WRITE,
                [TrelloOperations::NO_LIST],
                true,
                null,
                $cardLink
            ),
            new OperationDescriptor(
                self::OP_ADD_COMMENT,
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => $remoteId, 'text' => ['type' => 'string', 'title' => 'Comment', 'description' => 'The comment text', 'minLength' => 1, 'maxLength' => 16384]],
                    'required' => ['text'],
                ],
                [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'string'], 'remoteId' => ['type' => 'string']],
                    'required' => ['id', 'remoteId'],
                ],
                SideEffectClass::EXTERNAL_WRITE,
                [],
                false,
                null,
                $cardLink
            ),
            new OperationDescriptor(
                self::OP_GET_CARD,
                ['type' => 'object', 'properties' => ['remoteId' => $remoteId]],
                [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'name' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'listId' => ['type' => 'string'],
                        'due' => ['type' => 'string'],
                        'closed' => ['type' => 'boolean'],
                        'url' => ['type' => 'string'],
                        'labels' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['id', 'name', 'listId'],
                ],
                SideEffectClass::EXTERNAL_READ,
                [],
                true,
                [
                    'id' => '5f3a1c2b4d6e7f8091a2b3c4',
                    'name' => 'Fix the login redirect',
                    'description' => 'Users land on a blank page after signing in.',
                    'listId' => '5f3a1c2b4d6e7f8091a2b3c5',
                    'due' => '2026-12-31T12:00:00.000Z',
                    'closed' => false,
                    'url' => 'https://trello.com/c/AbCd1234',
                    'labels' => ['bug'],
                ],
                $cardLink
            ),
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function triggers(): array
    {
        return $this->webhooks()->triggers();
    }

    /**
     * The token's bucket: Trello limits each token. A connection without a token has no key (null; its calls are
     * refused for it anyway). The key is a hash, so the bucket name never holds the token.
     *
     * {@inheritdoc}
     */
    public function rateLimitKey(ConnectorConnection $connection): ?string
    {
        $token = $connection->secret(self::FIELD_TOKEN);

        return $token === null || $token === '' ? null : 'trello-token:' . substr(hash('sha256', $token), 0, 32);
    }

    /**
     * Two calls per connection at once, paced per token at Trello's published 100 calls per 10 seconds; a 429 waits for
     * its Retry-After (TrelloApi).
     *
     * {@inheritdoc}
     */
    public function limits(): ConnectorLimits
    {
        return (new ConnectorLimits(3, 15, self::CONCURRENCY_PER_CONNECTION))
            ->withRateLimit(new RateLimit(self::RATE_LIMIT_CALLS, self::RATE_LIMIT_WINDOW_SECONDS, self::RATE_LIMIT_BURST));
    }

    /**
     * {@inheritdoc}
     */
    public function test(ConnectorConnection $connection): ConnectionTestResult
    {
        try {
            $me = $this->api()->send('GET', '/members/me', $connection, ['fields' => 'username']);
            if ($me->status() === 401) {
                return new ConnectionTestResult(false, [], 'Trello refused the API key and token.');
            }
            if (!$me->isSuccess()) {
                return $this->failed($this->api()->failure($me, 'Reading the Trello member'));
            }
            $board = $this->defaultId($connection, self::FIELD_BOARD_ID);
            $list = $this->defaultId($connection, self::FIELD_LIST_ID);
            if ($board === false || $list === false) {
                return new ConnectionTestResult(false, [], 'The default board and list ids are 24 hexadecimal characters.');
            }
            if ($board !== null) {
                $result = $this->checkObject($connection, "/boards/{$board}", "The Trello board {$board}");
                if ($result !== null) {
                    return $result;
                }
            }
            if ($list !== null) {
                $result = $this->checkObject($connection, "/lists/{$list}", "The Trello list {$list}");
                if ($result !== null) {
                    return $result;
                }
            }
        } catch (ConnectorError $e) {
            return $this->failed($e);
        }

        return new ConnectionTestResult(true, [], 'The Trello token is ready.');
    }

    /**
     * {@inheritdoc}
     */
    public function execute(string $operation, array $input, ExecutionContext $context): OperationResult
    {
        $connection = $context->connection();
        switch ($operation) {
            case self::OP_CREATE_CARD:
                return $this->runner()->createCard($input, $connection);
            case self::OP_UPDATE_CARD:
                return $this->runner()->updateCard($input, $connection);
            case self::OP_MOVE_CARD:
                return $this->runner()->moveCard($input, $connection);
            case self::OP_ADD_COMMENT:
                return $this->runner()->addComment($input, $connection);
            case self::OP_GET_CARD:
                return $this->runner()->getCard($input, $connection);
            default:
                throw ConnectorError::nonRetryable('The Trello connector has no operation ' . var_export($operation, true) . '.');
        }
    }

    /**
     * The open lists of the connection's default board (config boardId): the id and name for listId, the name for
     * listName. Without a default board there is nothing to list, which is refused with the way to fix it.
     *
     * {@inheritdoc}
     */
    public function fieldOptions(ConnectorConnection $connection, string $operation, string $field, array $context): array
    {
        $isListField = ($field === self::FIELD_LIST_ID && in_array($operation, [self::OP_CREATE_CARD, self::OP_MOVE_CARD], true))
            || ($field === 'listName' && $operation === self::OP_MOVE_CARD);
        if (!$isListField) {
            throw ConnectorError::nonRetryable('The Trello connector has no choices for ' . $operation . ' ' . $field . '.');
        }
        $board = $this->defaultId($connection, self::FIELD_BOARD_ID);
        if (!is_string($board)) {
            throw ConnectorError::nonRetryable("Set the connection's default board id (24 hexadecimal characters) to choose a list.");
        }
        $options = [];
        foreach ($this->optionCalls()->openLists($board, $connection) as $list) {
            $name = trim($list['name']);
            if ($name === '') {
                continue;
            }
            $options[] = new FieldOption($field === 'listName' ? $name : $list['id'], $name);
        }

        return $options;
    }

    /**
     * {@inheritdoc}
     */
    public function preview(string $operation, array $input, ExecutionContext $context): RequestPreview
    {
        $connection = $context->connection();

        return $this->api()->preview($this->runner()->request($operation, $input, $connection), $connection);
    }

    /**
     * {@inheritdoc}
     */
    public function verifyWebhook(WebhookRequest $request, WebhookContext $context): bool
    {
        return $this->webhooks()->verify($request, $context->connection(), $context->registration());
    }

    /**
     * {@inheritdoc}
     */
    public function parseWebhook(WebhookRequest $request, ConnectorConnection $connection): WebhookEvent
    {
        return $this->webhooks()->parse($request);
    }

    /**
     * Trello has no challenge: it checks the URL with a HEAD request, which the endpoint answers.
     *
     * {@inheritdoc}
     */
    public function handshake(WebhookRequest $request, WebhookContext $context): ?HandshakeReply
    {
        return null;
    }

    /**
     * POST /webhooks: Trello checks the callback URL with a HEAD request before it answers.
     *
     * {@inheritdoc}
     */
    public function registerWebhook(ConnectorConnection $connection, string $scope, string $callbackUrl): RemoteWebhook
    {
        if (!TrelloOperations::isObjectId($scope)) {
            throw ConnectorError::nonRetryable('A Trello webhook watches a board: the scope must be a board id (24 hexadecimal characters).');
        }
        $request = new TrelloRequest('POST', '/webhooks', [], [
            'callbackURL' => $callbackUrl,
            'idModel' => $scope,
            'description' => 'Projects4Me',
        ]);
        $response = $this->api()->sendRequest($request, $connection);
        if (!$response->isSuccess()) {
            throw $this->api()->failure($response, "Registering the Trello webhook on {$scope}", [$callbackUrl]);
        }
        $id = $response->body()['id'] ?? null;
        if (!is_string($id) || trim($id) === '') {
            throw ConnectorError::nonRetryable('Trello created a webhook but did not answer with its id.');
        }

        return new RemoteWebhook($id);
    }

    /**
     * DELETE /webhooks/{id}.
     *
     * {@inheritdoc}
     */
    public function removeWebhook(ConnectorConnection $connection, string $remoteWebhookId): void
    {
        if (preg_match('/^[A-Za-z0-9]{1,64}\z/D', $remoteWebhookId) !== 1) {
            throw ConnectorError::nonRetryable('A Trello webhook id is letters and digits.');
        }
        $response = $this->api()->send('DELETE', '/webhooks/' . $remoteWebhookId, $connection);
        if (!$response->isSuccess()) {
            throw $this->api()->failure($response, "Removing the Trello webhook {$remoteWebhookId}");
        }
    }

    /**
     * Reads one object the connection names, for test(): null when it is readable, else the failed result.
     *
     * @throws ConnectorError
     */
    private function checkObject(ConnectorConnection $connection, string $path, string $label): ?ConnectionTestResult
    {
        $response = $this->api()->send('GET', $path, $connection, ['fields' => 'name']);
        if ($response->isSuccess()) {
            return null;
        }
        if ($response->status() === 404 || $response->status() === 400 || $response->status() === 401 || $response->status() === 403) {
            return new ConnectionTestResult(false, [], "{$label} was not found or the token cannot read it.");
        }

        return $this->failed($this->api()->failure($response, "Reading {$label}"));
    }

    /**
     * A default id of the connection's config: null when unset, false when set and not a Trello id.
     *
     * @return string|false|null
     */
    private function defaultId(ConnectorConnection $connection, string $field)
    {
        $value = $connection->config($field);
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return TrelloOperations::isObjectId($value) ? $value : false;
    }

    /**
     * A failed connection test from an error: credentials and permissions problems are a result, the rest (timeouts,
     * 5xx, rate limits) is thrown for the job to retry.
     *
     * @throws ConnectorError
     */
    private function failed(ConnectorError $error): ConnectionTestResult
    {
        if ($error->errorClass() === JobError::NEEDS_ATTENTION || $error->errorClass() === JobError::NON_RETRYABLE) {
            return new ConnectionTestResult(false, [], $error->getMessage());
        }
        throw $error;
    }

    private function webhooks(): TrelloWebhooks
    {
        if ($this->webhooks === null) {
            $this->webhooks = new TrelloWebhooks();
        }

        return $this->webhooks;
    }

    private function api(): TrelloApi
    {
        if ($this->api === null) {
            $this->api = new TrelloApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits());
        }

        return $this->api;
    }

    private function runner(): TrelloOperations
    {
        if ($this->operations === null) {
            $this->operations = new TrelloOperations($this->api());
        }

        return $this->operations;
    }

    /**
     * The calls of the field choices, with a short timeout: the editor waits for them (Integrations D-026).
     */
    private function optionCalls(): TrelloOperations
    {
        if ($this->optionCalls === null) {
            $this->optionCalls = new TrelloOperations(new TrelloApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits()->forFieldOptions()));
        }

        return $this->optionCalls;
    }
}
