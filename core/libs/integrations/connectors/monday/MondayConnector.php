<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Monday;

use Gaia\Libraries\Integrations\ConfigField;
use Gaia\Libraries\Integrations\ConnectionTestResult;
use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorDescription;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\ExecutionContext;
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
 * The monday.com connector, version 1 (Integrations D-023). A connection holds an API token (a secret field) and,
 * optionally, a default board id and the id of the board's status column. Calls go to https://api.monday.com/v2
 * through the guarded client, so an installation that sets an allowlist (INTEGRATIONS_HTTP_ALLOWED_HOSTS) must list
 * api.monday.com.
 *
 * Operations: create_item (creates a monday.item), update_item, set_status, add_update (each targets a monday.item)
 * and get_item (a read). test() runs the `me` query and reads the default board, writing nothing.
 * Webhooks: the connector registers and removes them on a board (RegistersWebhooks), echoes monday.com's challenge
 * (WebhookHandshake) and MondayWebhooks reads deliveries. They are not signed: the hook secret in the URL is the only
 * check (see MondayWebhooks and D-023).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Monday
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class MondayConnector implements Connector, RateLimitScoped, RegistersWebhooks, WebhookHandshake, ProvidesFieldOptions
{
    public const KEY = 'monday';
    public const VERSION = '1';
    public const AUTH_API_TOKEN = 'api_token';

    public const FIELD_BOARD_ID = 'boardId';
    public const FIELD_STATUS_COLUMN_ID = 'statusColumnId';
    public const FIELD_TOKEN = 'token';
    public const FIELD_GROUP_ID = 'groupId';
    public const FIELD_COLUMN_ID = 'columnId';
    public const FIELD_STATUS = 'status';

    public const OP_CREATE_ITEM = 'create_item';
    public const OP_UPDATE_ITEM = 'update_item';
    public const OP_SET_STATUS = 'set_status';
    public const OP_ADD_UPDATE = 'add_update';
    public const OP_GET_ITEM = 'get_item';

    /**
     * The inputs create_item and update_item pre-fill from an issue, read from the integration payload (Integrations
     * D-002, D-028). Board, group and column values are site-specific and get no default.
     */
    public const ISSUE_INPUT_DEFAULTS = ['name' => '{resource.subject}'];

    private const CONCURRENCY_PER_CONNECTION = 2;

    /**
     * monday.com's real limits are a complexity budget per account and minute (answered as a rate limited error,
     * which waits for the time monday.com names) and a per-minute request cap that depends on the plan. This pacing
     * is a conservative, self-imposed one so a busy connection rarely meets either.
     */
    private const RATE_LIMIT_CALLS = 200;
    private const RATE_LIMIT_WINDOW_SECONDS = 60;
    private const RATE_LIMIT_BURST = 25;

    private ?GuardedHttpClient $http;
    private ?MondayApi $api = null;
    private ?MondayOperations $operations = null;
    private ?MondayWebhooks $webhooks = null;
    private ?MondayFieldOptions $fieldOptions = null;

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
        return new ConnectorDescription(self::KEY, 'monday.com', self::VERSION, [self::AUTH_API_TOKEN], [
            new ConfigField(self::FIELD_BOARD_ID, 'Default board id', 'string', false),
            new ConfigField(self::FIELD_STATUS_COLUMN_ID, 'Status column id', 'string', false),
            new ConfigField(self::FIELD_TOKEN, 'API token', 'string', true, true),
        ], ['read', 'write']);
    }

    /**
     * {@inheritdoc}
     */
    public function operations(): array
    {
        $remoteId = ['type' => 'string', 'title' => 'Item', 'description' => 'The monday.com item id; the link supplies it'];
        $boardId = ['type' => 'string', 'title' => 'Board', 'description' => "The board's id (digits). Defaults to the connection's board id"];
        $name = ['type' => 'string', 'title' => 'Name', 'description' => "The item's name", 'minLength' => 1, 'maxLength' => 255];
        $columnValues = ['type' => 'object', 'title' => 'Column values', 'description' => 'Column values by column id, in monday.com\'s column value format'];
        $itemLink = OperationLink::targets('monday.item');
        $nameDefaults = ['issue' => self::ISSUE_INPUT_DEFAULTS];

        return [
            new OperationDescriptor(
                self::OP_CREATE_ITEM,
                [
                    'type' => 'object',
                    'properties' => [
                        'boardId' => $boardId,
                        'groupId' => [
                            'type' => 'string',
                            'title' => 'Group',
                            'description' => 'The group of the board to create the item in',
                            'x-options' => ['dependsOn' => []],
                        ],
                        'name' => $name,
                        'columnValues' => $columnValues,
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
                OperationLink::creates('monday.item'),
                $nameDefaults
            ),
            new OperationDescriptor(
                self::OP_UPDATE_ITEM,
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => $remoteId, 'boardId' => $boardId, 'name' => $name, 'columnValues' => $columnValues],
                ],
                ['type' => 'object', 'properties' => ['remoteId' => ['type' => 'string']], 'required' => ['remoteId']],
                SideEffectClass::EXTERNAL_WRITE,
                [],
                true,
                null,
                $itemLink,
                $nameDefaults
            ),
            new OperationDescriptor(
                self::OP_SET_STATUS,
                [
                    'type' => 'object',
                    'properties' => [
                        'remoteId' => $remoteId,
                        'boardId' => $boardId,
                        'columnId' => [
                            'type' => 'string',
                            'title' => 'Status column',
                            'description' => "The status column; defaults to the connection's status column id",
                            'x-options' => ['dependsOn' => []],
                        ],
                        'status' => [
                            'type' => 'string',
                            'title' => 'Status',
                            'minLength' => 1,
                            'maxLength' => 255,
                            'description' => "The label to set, e.g. Done. The choices are the labels of the status column, or of the connection's status column when none is chosen",
                            'x-options' => ['dependsOn' => ['columnId']],
                        ],
                    ],
                    'required' => ['status'],
                ],
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => ['type' => 'string'], 'status' => ['type' => 'string']],
                    'required' => ['remoteId', 'status'],
                ],
                SideEffectClass::EXTERNAL_WRITE,
                [],
                true,
                null,
                $itemLink
            ),
            new OperationDescriptor(
                self::OP_ADD_UPDATE,
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => $remoteId, 'text' => ['type' => 'string', 'title' => 'Text', 'description' => 'The update (comment) to add to the item', 'minLength' => 1, 'maxLength' => 65536]],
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
                $itemLink
            ),
            new OperationDescriptor(
                self::OP_GET_ITEM,
                ['type' => 'object', 'properties' => ['remoteId' => $remoteId]],
                [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'name' => ['type' => 'string'],
                        'state' => ['type' => 'string'],
                        'url' => ['type' => 'string'],
                        'boardId' => ['type' => 'string'],
                        'groupId' => ['type' => 'string'],
                        'columnValues' => ['type' => 'object', 'description' => 'The text of each column, by column id'],
                    ],
                    'required' => ['id', 'name'],
                ],
                SideEffectClass::EXTERNAL_READ,
                [],
                true,
                [
                    'id' => '1234567890',
                    'name' => 'Fix the login redirect',
                    'state' => 'active',
                    'url' => 'https://example.monday.com/boards/1234567000/pulses/1234567890',
                    'boardId' => '1234567000',
                    'groupId' => 'topics',
                    'columnValues' => ['status' => 'Working on it', 'date4' => '2026-12-31'],
                ],
                $itemLink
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
     * The token's bucket. A connection without a token has no key (null; its calls are refused for it anyway). The key
     * is a hash, so the bucket name never holds the token.
     *
     * {@inheritdoc}
     */
    public function rateLimitKey(ConnectorConnection $connection): ?string
    {
        $token = trim((string) $connection->secret(self::FIELD_TOKEN));

        return $token === '' ? null : 'monday-token:' . substr(hash('sha256', $token), 0, 32);
    }

    /**
     * Two calls per connection at once, paced per token; a rate limited answer waits for the time monday.com names
     * (MondayApi).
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
        $board = $connection->config(self::FIELD_BOARD_ID);
        $board = is_string($board) ? trim($board) : '';
        $column = $connection->config(self::FIELD_STATUS_COLUMN_ID);
        $column = is_string($column) ? trim($column) : '';
        if ($board !== '' && !MondayOperations::isId($board)) {
            return new ConnectionTestResult(false, [], 'The board id is digits.');
        }
        if ($column !== '' && !MondayOperations::isColumnId($column)) {
            return new ConnectionTestResult(false, [], 'The status column id is letters, digits and underscores.');
        }
        try {
            $me = $this->api()->sendRequest(new MondayRequest('query { me { id name } }'), $connection);
            if (!$me->isSuccess()) {
                return $this->failed($this->api()->failure($me, 'Reading the monday.com user'));
            }
            if (!is_array($me->data()['me'] ?? null)) {
                return new ConnectionTestResult(false, [], 'monday.com refused the API token.');
            }
            if ($board !== '') {
                $response = $this->api()->sendRequest(new MondayRequest(
                    'query ($ids: [ID!]) { boards (ids: $ids) { id name columns { id } } }',
                    ['ids' => [$board]]
                ), $connection);
                if (!$response->isSuccess()) {
                    return $this->failed($this->api()->failure($response, "Reading the monday.com board {$board}"));
                }
                $boards = $response->data()['boards'] ?? [];
                if (!is_array($boards) || !is_array($boards[0] ?? null)) {
                    return new ConnectionTestResult(false, [], "The monday.com board {$board} was not found or the token cannot read it.");
                }
                $columns = array_column((array) ($boards[0]['columns'] ?? []), 'id');
                if ($column !== '' && !in_array($column, $columns, true)) {
                    return new ConnectionTestResult(false, [], "The monday.com board {$board} has no column {$column}.");
                }
            }
        } catch (ConnectorError $e) {
            return $this->failed($e);
        }

        return new ConnectionTestResult(true, [], 'The monday.com token is ready.');
    }

    /**
     * {@inheritdoc}
     */
    public function execute(string $operation, array $input, ExecutionContext $context): OperationResult
    {
        $connection = $context->connection();
        switch ($operation) {
            case self::OP_CREATE_ITEM:
                return $this->runner()->createItem($input, $connection);
            case self::OP_UPDATE_ITEM:
                return $this->runner()->updateItem($input, $connection);
            case self::OP_SET_STATUS:
                return $this->runner()->setStatus($input, $connection);
            case self::OP_ADD_UPDATE:
                return $this->runner()->addUpdate($input, $connection);
            case self::OP_GET_ITEM:
                return $this->runner()->getItem($input, $connection);
            default:
                throw ConnectorError::nonRetryable('The monday.com connector has no operation ' . var_export($operation, true) . '.');
        }
    }

    /**
     * The board's groups, status columns and status labels (MondayFieldOptions).
     *
     * {@inheritdoc}
     */
    public function fieldOptions(ConnectorConnection $connection, string $operation, string $field, array $context): array
    {
        if ($operation !== self::OP_CREATE_ITEM && $operation !== self::OP_SET_STATUS) {
            throw ConnectorError::nonRetryable('The monday.com operation ' . var_export($operation, true) . ' has no choices.');
        }

        return $this->fieldChoices()->options($connection, $field, $context);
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
     * Board webhooks are unsigned: the hook secret in the URL, checked by the endpoint before this is asked, is the
     * only proof there is (D-007, D-023).
     *
     * {@inheritdoc}
     */
    public function verifyWebhook(WebhookRequest $request, WebhookContext $context): bool
    {
        return $this->webhooks()->verify($request);
    }

    /**
     * {@inheritdoc}
     */
    public function parseWebhook(WebhookRequest $request, ConnectorConnection $connection): WebhookEvent
    {
        return $this->webhooks()->parse($request);
    }

    /**
     * {@inheritdoc}
     */
    public function handshake(WebhookRequest $request, WebhookContext $context): ?HandshakeReply
    {
        return $this->webhooks()->handshake($request);
    }

    /**
     * create_webhook for each subscribed event on the board (monday.com posts its challenge to the callback URL before
     * it answers). One registration holds the ids of all of them, joined by commas; when one fails the ones already
     * made are removed again.
     *
     * {@inheritdoc}
     */
    public function registerWebhook(ConnectorConnection $connection, string $scope, string $callbackUrl): RemoteWebhook
    {
        if (!MondayOperations::isId($scope)) {
            throw ConnectorError::nonRetryable('A monday.com webhook watches a board: the scope must be a board id (digits).');
        }
        $query = 'mutation ($board: ID!, $url: String!, $event: WebhookEventType!) {'
            . ' create_webhook (board_id: $board, url: $url, event: $event) { id } }';
        $ids = [];
        try {
            foreach (MondayWebhooks::SUBSCRIBED as $event) {
                $response = $this->api()->sendRequest(new MondayRequest($query, ['board' => $scope, 'url' => $callbackUrl, 'event' => $event]), $connection);
                if (!$response->isSuccess()) {
                    throw $this->api()->failure($response, "Registering the monday.com {$event} webhook on {$scope}", [$callbackUrl]);
                }
                $created = $response->data()['create_webhook'] ?? null;
                $id = is_array($created) ? ($created['id'] ?? null) : null;
                $id = is_int($id) ? (string) $id : $id;
                if (!MondayOperations::isId($id)) {
                    throw ConnectorError::nonRetryable('monday.com created a webhook but did not answer with its id.');
                }
                $ids[] = $id;
            }
        } catch (ConnectorError $e) {
            $this->removeQuietly($connection, $ids);
            throw $e;
        }

        return new RemoteWebhook(implode(',', $ids));
    }

    /**
     * delete_webhook for each id of the registration. All are tried; the first failure is thrown after.
     *
     * {@inheritdoc}
     */
    public function removeWebhook(ConnectorConnection $connection, string $remoteWebhookId): void
    {
        $ids = explode(',', $remoteWebhookId);
        foreach ($ids as $id) {
            if (!MondayOperations::isId($id)) {
                throw ConnectorError::nonRetryable('A monday.com webhook id is digits.');
            }
        }
        $first = null;
        foreach ($ids as $id) {
            try {
                $response = $this->api()->sendRequest(new MondayRequest(
                    'mutation ($id: ID!) { delete_webhook (id: $id) { id } }',
                    ['id' => $id]
                ), $connection);
                if (!$response->isSuccess() && !$this->isAlreadyGone($response)) {
                    throw $this->api()->failure($response, "Removing the monday.com webhook {$id}");
                }
            } catch (ConnectorError $e) {
                $first = $first ?? $e;
            }
        }
        if ($first !== null) {
            throw $first;
        }
    }

    /**
     * Whether a failed delete only says the webhook is not there (monday.com dropped it), which is what removing wants.
     */
    private function isAlreadyGone(MondayResponse $response): bool
    {
        return $response->status() < 500 && $response->errors() !== []
            && preg_match('/not\s+found|does\s+not\s+exist|no\s+such/i', $response->message()) === 1;
    }

    /**
     * Remove webhooks made by a registration that then failed, ignoring errors (the original one is thrown).
     *
     * @param string[] $ids
     */
    private function removeQuietly(ConnectorConnection $connection, array $ids): void
    {
        foreach ($ids as $id) {
            try {
                $this->api()->sendRequest(new MondayRequest('mutation ($id: ID!) { delete_webhook (id: $id) { id } }', ['id' => $id]), $connection);
            } catch (ConnectorError $e) {
                // Best effort: the failure that stopped the registration is the one reported.
            }
        }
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

    private function fieldChoices(): MondayFieldOptions
    {
        if ($this->fieldOptions === null) {
            // A short timeout: the editor waits for the choices (Integrations D-026).
            $api = new MondayApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits()->forFieldOptions());
            $this->fieldOptions = new MondayFieldOptions($api);
        }

        return $this->fieldOptions;
    }

    private function webhooks(): MondayWebhooks
    {
        if ($this->webhooks === null) {
            $this->webhooks = new MondayWebhooks();
        }

        return $this->webhooks;
    }

    private function api(): MondayApi
    {
        if ($this->api === null) {
            $this->api = new MondayApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits());
        }

        return $this->api;
    }

    private function runner(): MondayOperations
    {
        if ($this->operations === null) {
            $this->operations = new MondayOperations($this->api());
        }

        return $this->operations;
    }
}
