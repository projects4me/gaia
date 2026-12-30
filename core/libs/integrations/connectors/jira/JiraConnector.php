<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Jira;

use Gaia\Libraries\Integrations\ConfigField;
use Gaia\Libraries\Integrations\ConnectionTestResult;
use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorDescription;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\InputFieldOptions;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\OperationDescriptor;
use Gaia\Libraries\Integrations\OperationLink;
use Gaia\Libraries\Integrations\OperationResult;
use Gaia\Libraries\Integrations\ProvidesCustomFields;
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
 * The Jira Cloud connector, version 1 (Integrations D-020). A connection holds the site URL
 * (https://<name>.atlassian.net), an optional default project key, the account email and an API token (Basic
 * authentication) and the webhook secret. Calls go to the site's REST API v3 through the guarded client, so an
 * installation that sets an allowlist (INTEGRATIONS_HTTP_ALLOWED_HOSTS) must list the site's host.
 *
 * Operations: create_issue (creates a jira.issue), update_issue, transition_issue, add_comment (each targets a
 * jira.issue) and get_issue (a read). test() reads the account (/rest/api/3/myself) and, when a default project is
 * set, that the account may browse it, writing nothing. Webhooks are JiraWebhooks'; the admin registers them in Jira.
 * The fields whose values the site decides (project, issue type, priority, status) offer them as choices
 * (ProvidesFieldOptions, JiraFieldOptions); the issue triggers list the site's custom fields (ProvidesCustomFields,
 * JiraCustomFields, D-029). create_issue and update_issue pre-fill summary, description and priority
 * from an issue (default inputs, D-028); project and issue type get no default. Two-way sync is not done: flows push
 * and receive changes through operations and triggers.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Jira
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JiraConnector implements Connector, RateLimitScoped, ProvidesFieldOptions, ProvidesCustomFields
{
    public const KEY = 'jira';
    public const VERSION = '1';
    public const AUTH_API_TOKEN = 'api_token';

    public const FIELD_SITE_URL = 'siteUrl';
    public const FIELD_PROJECT_KEY = 'projectKey';
    public const FIELD_EMAIL = 'email';
    public const FIELD_API_TOKEN = 'apiToken';
    public const FIELD_WEBHOOK_SECRET = 'webhookSecret';

    public const OP_CREATE_ISSUE = 'create_issue';
    public const OP_UPDATE_ISSUE = 'update_issue';
    public const OP_TRANSITION_ISSUE = 'transition_issue';
    public const OP_ADD_COMMENT = 'add_comment';
    public const OP_GET_ISSUE = 'get_issue';

    /**
     * Gaia's priorities (blocker, critical, high, medium, low), by the Jira priority name each becomes (the default
     * scheme's names).
     */
    public const PRIORITY_FROM_GAIA = ['blocker' => 'Highest', 'critical' => 'Highest', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];

    /**
     * The inputs create_issue and update_issue pre-fill from an issue, read from the integration payload
     * (Integrations D-002, D-028).
     */
    public const ISSUE_INPUT_DEFAULTS = [
        'summary' => '{resource.subject}',
        'description' => '{resource.description}',
        'priority' => ['expr' => ['valueMap' => [['field' => 'resource.priority'], self::PRIORITY_FROM_GAIA, 'Medium']]],
    ];

    /**
     * What the account needs on the default project.
     */
    public const BROWSE_PERMISSION = 'BROWSE_PROJECTS';

    private const CONCURRENCY_PER_CONNECTION = 2;

    /**
     * Jira Cloud rates by cost per site and does not publish one number; this paces a site at about 10 calls a second
     * (600 a minute, bursts of 20), well under the point budget of plain issue calls.
     */
    private const RATE_LIMIT_CALLS = 600;
    private const RATE_LIMIT_WINDOW_SECONDS = 60;
    private const RATE_LIMIT_BURST = 20;

    private ?GuardedHttpClient $http;
    private ?JiraApi $api = null;
    private ?JiraOperations $operations = null;
    private ?JiraWebhooks $webhooks = null;
    private ?JiraFieldOptions $fieldOptions = null;
    private ?JiraCustomFields $customFields = null;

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
        return new ConnectorDescription(self::KEY, 'Jira Cloud', self::VERSION, [self::AUTH_API_TOKEN], [
            new ConfigField(self::FIELD_SITE_URL, 'Site URL (https://<name>.atlassian.net)'),
            new ConfigField(self::FIELD_PROJECT_KEY, 'Default project key', 'string', false),
            new ConfigField(self::FIELD_EMAIL, 'Account email', 'string', true, true),
            new ConfigField(self::FIELD_API_TOKEN, 'API token', 'string', true, true),
            new ConfigField(self::FIELD_WEBHOOK_SECRET, 'Webhook secret', 'string', false, true),
        ], [self::BROWSE_PERMISSION]);
    }

    /**
     * {@inheritdoc}
     */
    public function operations(): array
    {
        $options = InputFieldOptions::MARKER;
        $project = ['type' => 'string', 'title' => 'Project', 'description' => "Defaults to the connection's project key", $options => []];
        $priority = ['type' => 'string', 'title' => 'Priority', 'description' => "The name of the priority, such as High; the project's default when left out", $options => []];
        $remoteId = ['type' => 'string', 'title' => 'Issue', 'description' => 'The Jira issue id or key; the link supplies it'];
        $summary = ['type' => 'string', 'title' => 'Summary', 'maxLength' => 255];
        $text = ['type' => 'string', 'title' => 'Text', 'description' => 'Plain text, sent as Atlassian Document Format'];
        $description = ['type' => 'string', 'title' => 'Description', 'description' => 'Plain text, sent as Atlassian Document Format'];
        $comment = ['type' => 'string', 'title' => 'Comment', 'description' => 'Plain text, sent as Atlassian Document Format'];
        $labels = ['type' => 'array', 'items' => ['type' => 'string']];
        $issueLink = OperationLink::targets('jira.issue');
        $issueDefaults = ['issue' => self::ISSUE_INPUT_DEFAULTS];

        return [
            new OperationDescriptor(
                self::OP_CREATE_ISSUE,
                [
                    'type' => 'object',
                    'properties' => [
                        'project' => $project,
                        'summary' => $summary,
                        'description' => $description,
                        'issueType' => ['type' => 'string', 'title' => 'Issue type', 'description' => 'Defaults to Task', $options => [InputFieldOptions::DEPENDS_ON => ['project']]],
                        'priority' => $priority,
                        'labels' => $labels,
                    ],
                    'required' => ['summary'],
                ],
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => ['type' => 'string'], 'remoteKey' => ['type' => 'string'], 'remoteUrl' => ['type' => 'string']],
                    'required' => ['remoteId', 'remoteKey', 'remoteUrl'],
                ],
                SideEffectClass::EXTERNAL_WRITE,
                [],
                false,
                null,
                OperationLink::creates('jira.issue'),
                $issueDefaults
            ),
            new OperationDescriptor(
                self::OP_UPDATE_ISSUE,
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => $remoteId, 'summary' => $summary, 'description' => $description, 'priority' => $priority, 'labels' => $labels],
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
                self::OP_TRANSITION_ISSUE,
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => $remoteId, 'status' => ['type' => 'string', 'title' => 'Status', 'description' => 'The name of the status to move the issue to', $options => []]],
                    'required' => ['status'],
                ],
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => ['type' => 'string'], 'status' => ['type' => 'string'], 'available' => ['type' => 'array', 'items' => ['type' => 'string']]],
                    'required' => ['remoteId', 'status'],
                ],
                SideEffectClass::EXTERNAL_WRITE,
                [JiraOperations::NO_TRANSITION],
                true,
                null,
                $issueLink
            ),
            new OperationDescriptor(
                self::OP_ADD_COMMENT,
                [
                    'type' => 'object',
                    'properties' => ['remoteId' => $remoteId, 'body' => $comment],
                    'required' => ['body'],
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
                $issueLink
            ),
            new OperationDescriptor(
                self::OP_GET_ISSUE,
                ['type' => 'object', 'properties' => ['remoteId' => $remoteId]],
                [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'key' => ['type' => 'string'],
                        'summary' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'status' => ['type' => 'string'],
                        'issueType' => ['type' => 'string'],
                        'priority' => ['type' => 'string'],
                        'labels' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'url' => ['type' => 'string'],
                    ],
                    'required' => ['id', 'key', 'summary', 'status'],
                ],
                SideEffectClass::EXTERNAL_READ,
                [],
                true,
                [
                    'id' => '10002',
                    'key' => 'PROJ-42',
                    'summary' => 'Fix the login redirect',
                    'description' => 'Users land on a blank page after signing in.',
                    'status' => 'In Progress',
                    'issueType' => 'Bug',
                    'priority' => 'High',
                    'labels' => ['login'],
                    'url' => 'https://example.atlassian.net/browse/PROJ-42',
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
     * {@inheritdoc}
     */
    public function customFields(ConnectorConnection $connection, string $eventType): array
    {
        if ($this->customFields === null) {
            // The editor waits for the list, like for choices (Integrations D-026, D-029).
            $this->customFields = new JiraCustomFields($this->editorApi());
        }

        return $this->customFields->fields($connection, $eventType);
    }

    /**
     * {@inheritdoc}
     */
    public function triggers(): array
    {
        return $this->webhooks()->triggers();
    }

    /**
     * The site's bucket: connections to one Jira site share its limit. A connection without a valid site URL has no
     * key (null; its calls are refused for it anyway).
     *
     * {@inheritdoc}
     */
    public function rateLimitKey(ConnectorConnection $connection): ?string
    {
        $site = JiraSite::tryFrom($connection->config(self::FIELD_SITE_URL, ''));

        return $site === null ? null : 'jira-site:' . $site->host();
    }

    /**
     * Two calls per connection at once, paced per site; a 429 waits for its Retry-After (JiraApi).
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
        if (JiraSite::tryFrom($connection->config(self::FIELD_SITE_URL)) === null) {
            return new ConnectionTestResult(false, [], 'The Jira site URL must be https://<name>.atlassian.net.');
        }
        try {
            $me = $this->api()->send('GET', '/rest/api/3/myself', $connection);
            if ($me->status() === 401 || $me->status() === 403) {
                return new ConnectionTestResult(false, [], 'Jira refused the account email and API token.');
            }
            if (!$me->isSuccess()) {
                return $this->failed($this->api()->failure($me, 'Reading the Jira account'), []);
            }

            $project = $connection->config(self::FIELD_PROJECT_KEY);
            if ($project === null || trim((string) $project) === '') {
                return new ConnectionTestResult(true, [], 'The Jira account is ready.');
            }
            $key = $this->runner()->projectKey([], $connection);
            $permissions = $this->api()->send('GET', '/rest/api/3/mypermissions?permissions=' . self::BROWSE_PERMISSION . '&projectKey=' . rawurlencode($key), $connection);
        } catch (ConnectorError $e) {
            return $this->failed($e, []);
        }
        if ($permissions->status() === 404) {
            return new ConnectionTestResult(false, [], "The Jira project {$key} was not found.");
        }
        if (!$permissions->isSuccess()) {
            return $this->failed($this->api()->failure($permissions, "Reading the permissions on {$key}"), []);
        }
        if (($permissions->body()['permissions'][self::BROWSE_PERMISSION]['havePermission'] ?? false) !== true) {
            return new ConnectionTestResult(false, [self::BROWSE_PERMISSION], "The Jira account cannot browse {$key}.");
        }

        return new ConnectionTestResult(true, [], "The Jira account can browse {$key}.");
    }

    /**
     * {@inheritdoc}
     */
    public function execute(string $operation, array $input, ExecutionContext $context): OperationResult
    {
        $connection = $context->connection();
        switch ($operation) {
            case self::OP_CREATE_ISSUE:
                return $this->runner()->createIssue($input, $connection, $context->idempotencyKey());
            case self::OP_UPDATE_ISSUE:
                return $this->runner()->updateIssue($input, $connection);
            case self::OP_TRANSITION_ISSUE:
                return $this->runner()->transitionIssue($input, $connection);
            case self::OP_ADD_COMMENT:
                return $this->runner()->addComment($input, $connection);
            case self::OP_GET_ISSUE:
                return $this->runner()->getIssue($input, $connection);
            default:
                throw ConnectorError::nonRetryable('The Jira connector has no operation ' . var_export($operation, true) . '.');
        }
    }

    /**
     * {@inheritdoc}
     */
    public function preview(string $operation, array $input, ExecutionContext $context): RequestPreview
    {
        $connection = $context->connection();

        return $this->api()->preview($this->runner()->request($operation, $input, $connection, $context->idempotencyKey()), $connection);
    }

    /**
     * {@inheritdoc}
     */
    public function verifyWebhook(WebhookRequest $request, WebhookContext $context): bool
    {
        return $this->webhooks()->verify($request, $context->connection());
    }

    /**
     * {@inheritdoc}
     */
    public function parseWebhook(WebhookRequest $request, ConnectorConnection $connection): WebhookEvent
    {
        return $this->webhooks()->parse($request);
    }

    /**
     * A failed connection test from an error: credentials and permissions problems are a result, the rest (timeouts,
     * 5xx, rate limits) is thrown for the job to retry.
     *
     * @throws ConnectorError
     */
    private function failed(ConnectorError $error, array $missing): ConnectionTestResult
    {
        if ($error->errorClass() === JobError::NEEDS_ATTENTION || $error->errorClass() === JobError::NON_RETRYABLE) {
            return new ConnectionTestResult(false, $missing, $error->getMessage());
        }
        throw $error;
    }

    private function webhooks(): JiraWebhooks
    {
        if ($this->webhooks === null) {
            $this->webhooks = new JiraWebhooks();
        }

        return $this->webhooks;
    }

    private function api(): JiraApi
    {
        if ($this->api === null) {
            $this->api = new JiraApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits());
        }

        return $this->api;
    }

    private function fieldChoices(): JiraFieldOptions
    {
        if ($this->fieldOptions === null) {
            // A short timeout: the editor waits for the choices (Integrations D-026).
            $this->fieldOptions = new JiraFieldOptions($this->editorApi());
        }

        return $this->fieldOptions;
    }

    /**
     * The API the editor's reads use, with the short field-options timeout (Integrations D-026, D-029).
     */
    private function editorApi(): JiraApi
    {
        return new JiraApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits()->forFieldOptions());
    }

    private function runner(): JiraOperations
    {
        if ($this->operations === null) {
            $this->operations = new JiraOperations($this->api());
        }

        return $this->operations;
    }
}
