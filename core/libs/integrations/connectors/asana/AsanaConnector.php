<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Asana;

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
use Gaia\Libraries\Integrations\ParsesWebhookBatches;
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
 * The Asana connector, version 1 (Integrations D-022). A connection holds a personal access token (a secret field)
 * and, optionally, a workspace gid and a default project gid. Calls go to https://app.asana.com/api/1.0 through the
 * guarded client, so an installation that sets an allowlist (INTEGRATIONS_HTTP_ALLOWED_HOSTS) must list app.asana.com.
 *
 * Operations: create_task (creates an asana.task), update_task, move_to_section, add_comment (each targets an
 * asana.task) and get_task (a read). test() reads /users/me and the default project, writing nothing.
 * Webhooks: the connector registers and removes them on a project (RegistersWebhooks), echoes and keeps Asana's
 * `X-Hook-Secret` (WebhookHandshake) and AsanaWebhooks verifies deliveries and splits their batches
 * (ParsesWebhookBatches). It lists the choices of `projectGid`, `sectionGid` and `sectionName` (ProvidesFieldOptions,
 * AsanaFieldOptions).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Asana
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AsanaConnector implements Connector, RateLimitScoped, RegistersWebhooks, WebhookHandshake, ParsesWebhookBatches, ProvidesFieldOptions
{
    public const KEY = 'asana';
    public const VERSION = '1';
    public const AUTH_PERSONAL_ACCESS_TOKEN = 'personal_access_token';

    public const FIELD_WORKSPACE_GID = 'workspaceGid';
    public const FIELD_PROJECT_GID = 'projectGid';
    public const FIELD_TOKEN = 'token';

    public const OP_CREATE_TASK = 'create_task';
    public const OP_UPDATE_TASK = 'update_task';
    public const OP_MOVE_TO_SECTION = 'move_to_section';
    public const OP_ADD_COMMENT = 'add_comment';
    public const OP_GET_TASK = 'get_task';

    /**
     * The inputs create_task and update_task pre-fill from an issue, read from the integration payload (Integrations
     * D-002, D-028). The project and section are site-specific and get no default.
     */
    public const ISSUE_INPUT_DEFAULTS = [
        'name' => '{resource.subject}',
        'description' => '{resource.description}',
    ];

    private const CONCURRENCY_PER_CONNECTION = 2;

    /**
     * Asana allows 150 requests per minute for each token on a free domain (1500 on paid ones); the free limit is
     * the one that holds for every connection.
     */
    private const RATE_LIMIT_CALLS = 150;
    private const RATE_LIMIT_WINDOW_SECONDS = 60;
    private const RATE_LIMIT_BURST = 25;

    private ?GuardedHttpClient $http;
    private ?AsanaApi $api = null;
    private ?AsanaOperations $operations = null;
    private ?AsanaWebhooks $webhooks = null;
    private ?AsanaFieldOptions $fieldOptions = null;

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
        return new ConnectorDescription(self::KEY, 'Asana', self::VERSION, [self::AUTH_PERSONAL_ACCESS_TOKEN], [
            new ConfigField(self::FIELD_WORKSPACE_GID, 'Workspace gid', 'string', false),
            new ConfigField(self::FIELD_PROJECT_GID, 'Default project gid', 'string', false),
            new ConfigField(self::FIELD_TOKEN, 'Personal access token', 'string', true, true),
        ], ['read', 'write']);
    }

    /**
     * {@inheritdoc}
     */
    public function operations(): array
    {
        $remoteId = ['type' => 'string', 'title' => 'Task', 'description' => 'The Asana task gid; the link supplies it'];
        $name = ['type' => 'string', 'title' => 'Name', 'description' => 'The task name', 'minLength' => 1, 'maxLength' => 1024];
        $description = ['type' => 'string', 'title' => 'Description', 'description' => 'The task description (its notes)', 'maxLength' => 65536];
        $due = ['type' => 'string', 'title' => 'Due', 'description' => 'An ISO 8601 date (a due date) or date-time (a due time); empty clears it'];
        $taskLink = OperationLink::targets('asana.task');

        return [
            new OperationDescriptor(
                self::OP_CREATE_TASK,
                [
                    'type' => 'object',
                    'properties' => [
                        'projectGid' => [
                            'type' => 'string',
                            'title' => 'Project',
                            'description' => "Defaults to the connection's project gid",
                            'x-options' => ['dependsOn' => []],
                        ],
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
                OperationLink::creates('asana.task'),
                ['issue' => self::ISSUE_INPUT_DEFAULTS]
            ),
            new OperationDescriptor(
                self::OP_UPDATE_TASK,
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => $remoteId, 'name' => $name, 'description' => $description, 'due' => $due],
                ],
                ['type' => 'object', 'properties' => ['remoteId' => ['type' => 'string']], 'required' => ['remoteId']],
                SideEffectClass::EXTERNAL_WRITE,
                [],
                true,
                null,
                $taskLink,
                ['issue' => self::ISSUE_INPUT_DEFAULTS]
            ),
            new OperationDescriptor(
                self::OP_MOVE_TO_SECTION,
                [
                    'type' => 'object',
                    'properties' => [
                        'remoteId' => $remoteId,
                        'sectionGid' => [
                            'type' => 'string',
                            'title' => 'Section',
                            'description' => 'A section gid',
                            'x-options' => ['dependsOn' => ['projectGid']],
                        ],
                        'sectionName' => [
                            'type' => 'string',
                            'title' => 'Section name',
                            'description' => 'The name of a section of the project; used when no sectionGid is given',
                            'x-options' => ['dependsOn' => ['projectGid']],
                        ],
                        'projectGid' => [
                            'type' => 'string',
                            'title' => 'Project',
                            'description' => "The project whose sections are searched by name; defaults to the connection's",
                            'x-options' => ['dependsOn' => []],
                        ],
                    ],
                ],
                [
                    'type' => 'object',
                    'properties' => [
                        'remoteId' => ['type' => 'string'],
                        'sectionGid' => ['type' => 'string'],
                        'sectionName' => ['type' => 'string'],
                        'available' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['remoteId'],
                ],
                SideEffectClass::EXTERNAL_WRITE,
                [AsanaOperations::NO_SECTION],
                true,
                null,
                $taskLink
            ),
            new OperationDescriptor(
                self::OP_ADD_COMMENT,
                [
                    'type' => 'object',
                    'properties' => [
                        'remoteId' => $remoteId,
                        'text' => ['type' => 'string', 'title' => 'Comment', 'description' => 'The comment text', 'minLength' => 1, 'maxLength' => 65536],
                    ],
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
                $taskLink
            ),
            new OperationDescriptor(
                self::OP_GET_TASK,
                ['type' => 'object', 'properties' => ['remoteId' => $remoteId]],
                [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'name' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                        'completed' => ['type' => 'boolean'],
                        'due' => ['type' => 'string'],
                        'url' => ['type' => 'string'],
                        'sectionGids' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['id', 'name'],
                ],
                SideEffectClass::EXTERNAL_READ,
                [],
                true,
                [
                    'id' => '1209876543210001',
                    'name' => 'Fix the login redirect',
                    'notes' => 'Users land on a blank page after signing in.',
                    'completed' => false,
                    'due' => '2026-12-31',
                    'url' => 'https://app.asana.com/0/1209876543210000/1209876543210001',
                    'sectionGids' => ['1209876543210002'],
                ],
                $taskLink
            ),
        ];
    }

    /**
     * The projects of the connection's workspace and the sections of a project (AsanaFieldOptions).
     *
     * {@inheritdoc}
     */
    public function fieldOptions(ConnectorConnection $connection, string $operation, string $field, array $context): array
    {
        if ($this->fieldOptions === null) {
            // A short timeout: the editor waits for the choices (Integrations D-026).
            $api = new AsanaApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits()->forFieldOptions());
            $this->fieldOptions = new AsanaFieldOptions($api);
        }

        return $this->fieldOptions->of($connection, $field, $context);
    }

    /**
     * {@inheritdoc}
     */
    public function triggers(): array
    {
        return $this->webhooks()->triggers();
    }

    /**
     * The token's bucket: Asana limits each token. A connection without a token has no key (null; its calls are
     * refused for it anyway). The key is a hash, so the bucket name never holds the token.
     *
     * {@inheritdoc}
     */
    public function rateLimitKey(ConnectorConnection $connection): ?string
    {
        $token = $connection->secret(self::FIELD_TOKEN);

        return $token === null || $token === '' ? null : 'asana-token:' . substr(hash('sha256', $token), 0, 32);
    }

    /**
     * Two calls per connection at once, paced per token at Asana's published 150 calls per minute; a 429 waits for
     * its Retry-After (AsanaApi).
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
            $me = $this->api()->send('GET', '/users/me', $connection, ['opt_fields' => 'name']);
            if ($me->status() === 401) {
                return new ConnectionTestResult(false, [], 'Asana refused the personal access token.');
            }
            if (!$me->isSuccess()) {
                return $this->failed($this->api()->failure($me, 'Reading the Asana user'));
            }
            foreach ([self::FIELD_WORKSPACE_GID, self::FIELD_PROJECT_GID] as $field) {
                $value = $connection->config($field);
                if ($value !== null && !(is_string($value) && trim($value) === '') && !AsanaOperations::isGid($value)) {
                    return new ConnectionTestResult(false, [], 'The workspace and project gids are digits.');
                }
            }
            $project = $connection->config(self::FIELD_PROJECT_GID);
            $project = is_string($project) ? trim($project) : '';
            if ($project !== '') {
                $response = $this->api()->send('GET', "/projects/{$project}", $connection, ['opt_fields' => 'name']);
                if (in_array($response->status(), [400, 401, 403, 404], true)) {
                    return new ConnectionTestResult(false, [], "The Asana project {$project} was not found or the token cannot read it.");
                }
                if (!$response->isSuccess()) {
                    return $this->failed($this->api()->failure($response, "Reading the Asana project {$project}"));
                }
            }
        } catch (ConnectorError $e) {
            return $this->failed($e);
        }

        return new ConnectionTestResult(true, [], 'The Asana token is ready.');
    }

    /**
     * {@inheritdoc}
     */
    public function execute(string $operation, array $input, ExecutionContext $context): OperationResult
    {
        $connection = $context->connection();
        switch ($operation) {
            case self::OP_CREATE_TASK:
                return $this->runner()->createTask($input, $connection);
            case self::OP_UPDATE_TASK:
                return $this->runner()->updateTask($input, $connection);
            case self::OP_MOVE_TO_SECTION:
                return $this->runner()->moveToSection($input, $connection);
            case self::OP_ADD_COMMENT:
                return $this->runner()->addComment($input, $connection);
            case self::OP_GET_TASK:
                return $this->runner()->getTask($input, $connection);
            default:
                throw ConnectorError::nonRetryable('The Asana connector has no operation ' . var_export($operation, true) . '.');
        }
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
        return $this->webhooks()->verify($request, $context->registration());
    }

    /**
     * Asana's deliveries are batches (ParsesWebhookBatches), which the intake reads through parseWebhookBatch.
     *
     * {@inheritdoc}
     */
    public function parseWebhook(WebhookRequest $request, ConnectorConnection $connection): WebhookEvent
    {
        throw ConnectorError::nonRetryable('An Asana delivery carries a list of events: read it with parseWebhookBatch.');
    }

    /**
     * {@inheritdoc}
     */
    public function parseWebhookBatch(WebhookRequest $request, ConnectorConnection $connection): array
    {
        return $this->webhooks()->parseBatch($request);
    }

    /**
     * {@inheritdoc}
     */
    public function handshake(WebhookRequest $request, WebhookContext $context): ?HandshakeReply
    {
        return $this->webhooks()->handshake($request);
    }

    /**
     * POST /webhooks: Asana posts the handshake to the callback URL before it answers.
     *
     * {@inheritdoc}
     */
    public function registerWebhook(ConnectorConnection $connection, string $scope, string $callbackUrl): RemoteWebhook
    {
        if (!AsanaOperations::isGid($scope)) {
            throw ConnectorError::nonRetryable('An Asana webhook watches a project: the scope must be a project gid (digits).');
        }
        $request = new AsanaRequest('POST', '/webhooks', [], ['data' => [
            'resource' => $scope,
            'target' => $callbackUrl,
            'filters' => [
                ['resource_type' => 'task', 'action' => 'added'],
                ['resource_type' => 'task', 'action' => 'changed'],
                ['resource_type' => 'story', 'action' => 'added'],
            ],
        ]]);
        $response = $this->api()->sendRequest($request, $connection);
        if (!$response->isSuccess()) {
            throw $this->api()->failure($response, "Registering the Asana webhook on {$scope}", [$callbackUrl]);
        }
        $id = $response->data()['gid'] ?? null;
        if (!is_string($id) || trim($id) === '') {
            throw ConnectorError::nonRetryable('Asana created a webhook but did not answer with its gid.');
        }

        return new RemoteWebhook($id);
    }

    /**
     * DELETE /webhooks/{gid}.
     *
     * {@inheritdoc}
     */
    public function removeWebhook(ConnectorConnection $connection, string $remoteWebhookId): void
    {
        if (!AsanaOperations::isGid($remoteWebhookId)) {
            throw ConnectorError::nonRetryable('An Asana webhook gid is digits.');
        }
        $response = $this->api()->send('DELETE', '/webhooks/' . $remoteWebhookId, $connection);
        if (!$response->isSuccess()) {
            throw $this->api()->failure($response, "Removing the Asana webhook {$remoteWebhookId}");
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

    private function webhooks(): AsanaWebhooks
    {
        if ($this->webhooks === null) {
            $this->webhooks = new AsanaWebhooks();
        }

        return $this->webhooks;
    }

    private function api(): AsanaApi
    {
        if ($this->api === null) {
            $this->api = new AsanaApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits());
        }

        return $this->api;
    }

    private function runner(): AsanaOperations
    {
        if ($this->operations === null) {
            $this->operations = new AsanaOperations($this->api());
        }

        return $this->operations;
    }
}
