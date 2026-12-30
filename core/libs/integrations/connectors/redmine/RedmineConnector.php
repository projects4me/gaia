<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Redmine;

use Gaia\Libraries\Integrations\ConfigField;
use Gaia\Libraries\Integrations\ConnectionTestResult;
use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorDescription;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\InputFieldOptions;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\OperationResult;
use Gaia\Libraries\Integrations\ProvidesFieldOptions;
use Gaia\Libraries\Integrations\RateLimit;
use Gaia\Libraries\Integrations\RateLimitScoped;
use Gaia\Libraries\Integrations\RequestPreview;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookEvent;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Workflows\SideEffectClass;

/**
 * The Redmine connector, version 1, outbound only (Integrations D-024). A connection holds the instance's https base
 * URL, an optional default project (identifier or id) and an API key (a secret field, sent as X-Redmine-API-Key).
 * Calls go through the guarded client, so an instance on a private network is refused by its SSRF policy unless the
 * installation's allowlist (INTEGRATIONS_HTTP_ALLOWED_HOSTS) names the host.
 *
 * Operations: create_issue (creates a redmine.issue), update_issue, set_status, add_note (each targets a
 * redmine.issue) and get_issue (a read). test() reads /users/current.json and the default project, writing nothing.
 * Redmine has no webhooks: the connector declares no triggers and verifies no delivery. The fields whose values the
 * instance decides (project, tracker, status) offer them as choices (ProvidesFieldOptions, RedmineFieldOptions).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Redmine
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RedmineConnector implements Connector, RateLimitScoped, ProvidesFieldOptions
{
    public const KEY = 'redmine';
    public const VERSION = '1';
    public const AUTH_API_KEY = 'api_key';

    public const FIELD_BASE_URL = 'baseUrl';
    public const FIELD_PROJECT = 'projectIdentifier';
    public const FIELD_API_KEY = 'apiKey';

    public const OP_CREATE_ISSUE = 'create_issue';
    public const OP_UPDATE_ISSUE = 'update_issue';
    public const OP_SET_STATUS = 'set_status';
    public const OP_ADD_NOTE = 'add_note';
    public const OP_GET_ISSUE = 'get_issue';

    /**
     * The inputs create_issue and update_issue pre-fill from an issue, read from the integration payload
     * (Integrations D-002, D-028). Project, tracker and priority ids are the instance's own and get no default.
     */
    public const ISSUE_INPUT_DEFAULTS = [
        'subject' => '{resource.subject}',
        'description' => '{resource.description}',
    ];

    private const CONCURRENCY_PER_CONNECTION = 2;

    /**
     * Redmine has no rate limit of its own; this is a self-imposed pacing so a busy connection cannot flood a
     * (usually small, self-hosted) instance.
     */
    private const RATE_LIMIT_CALLS = 120;
    private const RATE_LIMIT_WINDOW_SECONDS = 60;
    private const RATE_LIMIT_BURST = 20;

    private ?GuardedHttpClient $http;
    private ?RedmineApi $api = null;
    private ?RedmineOperations $operations = null;
    private ?RedmineFieldOptions $fieldOptions = null;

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
        return new ConnectorDescription(self::KEY, 'Redmine', self::VERSION, [self::AUTH_API_KEY], [
            new ConfigField(self::FIELD_BASE_URL, 'Base URL (https://redmine.example.com)', 'url'),
            new ConfigField(self::FIELD_PROJECT, 'Default project identifier', 'string', false),
            new ConfigField(self::FIELD_API_KEY, 'API key', 'string', true, true),
        ], ['read', 'write']);
    }

    /**
     * {@inheritdoc}
     */
    public function operations(): array
    {
        $options = InputFieldOptions::MARKER;
        $remoteId = ['type' => 'string', 'title' => 'Issue', 'description' => 'The Redmine issue id; the link supplies it'];
        $subject = ['type' => 'string', 'title' => 'Subject', 'minLength' => 1, 'maxLength' => 255];
        $description = ['type' => 'string', 'title' => 'Description', 'maxLength' => 65536];
        $assignee = ['type' => 'string', 'title' => 'Assignee', 'description' => 'The Redmine user id to assign to'];
        $dueDate = ['type' => 'string', 'title' => 'Due date', 'description' => 'YYYY-MM-DD'];
        $priority = ['type' => 'string', 'title' => 'Priority', 'description' => 'The Redmine priority id'];
        $issueLink = OperationLink::targets('redmine.issue');
        $issueDefaults = ['issue' => self::ISSUE_INPUT_DEFAULTS];

        return [
            new OperationDescriptor(
                self::OP_CREATE_ISSUE,
                [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'title' => 'Project', 'description' => "The project id or identifier; defaults to the connection's project", $options => []],
                        'subject' => $subject,
                        'description' => $description,
                        'trackerId' => ['type' => 'string', 'title' => 'Tracker', 'description' => "The Redmine tracker id; the project's trackers are offered", $options => [InputFieldOptions::DEPENDS_ON => ['project']]],
                        'priorityId' => $priority,
                        'assigneeId' => $assignee,
                        'dueDate' => $dueDate,
                    ],
                    'required' => ['subject'],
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
                OperationLink::creates('redmine.issue'),
                $issueDefaults
            ),
            new OperationDescriptor(
                self::OP_UPDATE_ISSUE,
                [
                    'type' => 'object',
                    'properties' => [
                        'remoteId' => $remoteId,
                        'subject' => $subject,
                        'description' => $description,
                        'priorityId' => $priority,
                        'assigneeId' => $assignee,
                        'dueDate' => $dueDate,
                    ],
                ],
                ['type' => 'object', 'properties' => ['remoteId' => ['type' => 'string']], 'required' => ['remoteId']],
                SideEffectClass::EXTERNAL_WRITE,
                [],
                true,
                null,
                $issueLink,
                $issueDefaults
            ),
            new OperationDescriptor(
                self::OP_SET_STATUS,
                [
                    'type' => 'object',
                    'properties' => [
                        'remoteId' => $remoteId,
                        'status' => ['type' => 'string', 'title' => 'Status name', 'minLength' => 1, 'maxLength' => 255, 'description' => 'The status name, e.g. Closed'],
                        'statusId' => ['type' => 'string', 'title' => 'Status', 'description' => 'The status id, instead of its name', $options => []],
                    ],
                ],
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => ['type' => 'string'], 'statusId' => ['type' => 'string']],
                    'required' => ['remoteId', 'statusId'],
                ],
                SideEffectClass::EXTERNAL_WRITE,
                [RedmineOperations::NO_STATUS],
                true,
                null,
                $issueLink
            ),
            new OperationDescriptor(
                self::OP_ADD_NOTE,
                [
                    'type' => 'object',
                    'properties' => [
                        'remoteId' => $remoteId,
                        'text' => ['type' => 'string', 'title' => 'Note', 'minLength' => 1, 'maxLength' => 65536],
                        'private' => ['type' => 'boolean', 'title' => 'Private', 'description' => 'Whether the note is private'],
                    ],
                    'required' => ['text'],
                ],
                ['type' => 'object', 'properties' => ['remoteId' => ['type' => 'string']], 'required' => ['remoteId']],
                SideEffectClass::EXTERNAL_WRITE,
                [],
                false,
                null,
                $issueLink
            ),
            new OperationDescriptor(
                self::OP_GET_ISSUE,
                ['type' => 'object', 'properties' => ['remoteId' => $remoteId]],
                [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'subject' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'status' => ['type' => 'string'],
                        'statusId' => ['type' => 'string'],
                        'project' => ['type' => 'string'],
                        'assignee' => ['type' => 'string'],
                        'dueDate' => ['type' => 'string'],
                        'url' => ['type' => 'string'],
                    ],
                    'required' => ['id', 'subject'],
                ],
                SideEffectClass::EXTERNAL_READ,
                [],
                true,
                [
                    'id' => '1234',
                    'subject' => 'Fix the login redirect',
                    'description' => 'The redirect drops the query string.',
                    'status' => 'In Progress',
                    'statusId' => '2',
                    'project' => 'Website',
                    'assignee' => 'Alex Doe',
                    'dueDate' => '2026-12-31',
                    'url' => 'https://redmine.example.com/issues/1234',
                ],
                $issueLink
            ),
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function fieldOptions(ConnectorConnection $connection, string $operation, string $field, array $context): array
    {
        return $this->fieldChoices()->options($connection, $field, $context);
    }

    /**
     * Redmine sends no webhooks, so there is nothing to accept.
     *
     * {@inheritdoc}
     */
    public function triggers(): array
    {
        return [];
    }

    /**
     * The key's bucket on its instance. A connection without a key has none (null; its calls are refused for it
     * anyway). The key is a hash, so the bucket name never holds the API key.
     *
     * {@inheritdoc}
     */
    public function rateLimitKey(ConnectorConnection $connection): ?string
    {
        $key = trim((string) $connection->secret(self::FIELD_API_KEY));
        $site = RedmineSite::tryFrom($connection->config(self::FIELD_BASE_URL));

        return $key === '' || $site === null ? null : 'redmine-key:' . substr(hash('sha256', $site->baseUrl() . "\n" . $key), 0, 32);
    }

    /**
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
        if (RedmineSite::tryFrom($connection->config(self::FIELD_BASE_URL)) === null) {
            return new ConnectionTestResult(false, [], 'The Redmine base URL must be an https URL such as https://redmine.example.com.');
        }
        $project = $connection->config(self::FIELD_PROJECT);
        $project = is_string($project) ? trim($project) : '';
        if ($project !== '' && !RedmineOperations::isProject($project)) {
            return new ConnectionTestResult(false, [], 'The project identifier is lower case letters, digits, dashes and underscores.');
        }
        try {
            $me = $this->api()->send('GET', '/users/current.json', $connection);
            if (!$me->isSuccess()) {
                return $this->failed($this->api()->failure($me, 'Reading the Redmine user'));
            }
            if ($me->member('user') === []) {
                return new ConnectionTestResult(false, [], 'Redmine did not answer with a user; check the base URL and the API key.');
            }
            if ($project !== '') {
                $response = $this->api()->send('GET', '/projects/' . rawurlencode($project) . '.json', $connection);
                if ($response->status() === 404) {
                    return new ConnectionTestResult(false, [], "The Redmine project {$project} was not found or the key cannot read it.");
                }
                if (!$response->isSuccess()) {
                    return $this->failed($this->api()->failure($response, "Reading the Redmine project {$project}"));
                }
            }
        } catch (ConnectorError $e) {
            return $this->failed($e);
        }

        return new ConnectionTestResult(true, [], 'The Redmine connection is ready.');
    }

    /**
     * {@inheritdoc}
     */
    public function execute(string $operation, array $input, ExecutionContext $context): OperationResult
    {
        $connection = $context->connection();
        switch ($operation) {
            case self::OP_CREATE_ISSUE:
                return $this->runner()->createIssue($input, $connection);
            case self::OP_UPDATE_ISSUE:
                return $this->runner()->updateIssue($input, $connection);
            case self::OP_SET_STATUS:
                return $this->runner()->setStatus($input, $connection);
            case self::OP_ADD_NOTE:
                return $this->runner()->addNote($input, $connection);
            case self::OP_GET_ISSUE:
                return $this->runner()->getIssue($input, $connection);
            default:
                throw ConnectorError::nonRetryable('The Redmine connector has no operation ' . var_export($operation, true) . '.');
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
     * Redmine has no webhooks: no delivery is ever verified.
     *
     * {@inheritdoc}
     */
    public function verifyWebhook(WebhookRequest $request, WebhookContext $context): bool
    {
        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function parseWebhook(WebhookRequest $request, ConnectorConnection $connection): WebhookEvent
    {
        throw ConnectorError::nonRetryable('The Redmine connector receives no webhooks.');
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

    private function fieldChoices(): RedmineFieldOptions
    {
        if ($this->fieldOptions === null) {
            // A short timeout: the editor waits for the choices (Integrations D-026).
            $api = new RedmineApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits()->forFieldOptions());
            $this->fieldOptions = new RedmineFieldOptions($api);
        }

        return $this->fieldOptions;
    }

    private function api(): RedmineApi
    {
        if ($this->api === null) {
            $this->api = new RedmineApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits());
        }

        return $this->api;
    }

    private function runner(): RedmineOperations
    {
        if ($this->operations === null) {
            $this->operations = new RedmineOperations($this->api());
        }

        return $this->operations;
    }
}
