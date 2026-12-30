<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\GitHub;

use Gaia\Libraries\Integrations\ConfigField;
use Gaia\Libraries\Integrations\ConnectionTestResult;
use Gaia\Libraries\Integrations\Connector;
use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorDescription;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\OperationDescriptor;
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
 * The GitHub connector, version 1 (Process Platform — Integration platform §12; PP-014: a GitHub App installation, not
 * a personal token). A connection holds the App id, its private key, the installation id, the webhook secret and a
 * default repository. Each call authenticates as the App (an RS256 JWT) and exchanges that for an installation token,
 * reused while valid for the life of this object (one job).
 *
 * Operations (external_write): create_release, create_tag (lightweight) and create_issue_comment; a release or tag
 * that already exists is the already_exists outcome. test() reads the installation's permissions and, when a default
 * repository is set, that the installation can see it, writing nothing. Webhooks (deployment_status, release and
 * push, signed with the connection's webhook secret) are GitHubWebhooks'.
 *
 * Calls go to api.github.com through the guarded client, so an installation that sets an allowlist
 * (INTEGRATIONS_HTTP_ALLOWED_HOSTS) must list api.github.com.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\GitHub
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class GitHubConnector implements Connector, RateLimitScoped, ProvidesFieldOptions
{
    public const KEY = 'github';
    public const VERSION = '1';
    public const AUTH_GITHUB_APP = 'github_app';

    public const FIELD_APP_ID = 'appId';
    public const FIELD_PRIVATE_KEY = 'privateKey';
    public const FIELD_INSTALLATION_ID = 'installationId';
    public const FIELD_WEBHOOK_SECRET = 'webhookSecret';
    public const FIELD_OWNER = 'owner';
    public const FIELD_REPOSITORY = 'repository';

    public const OP_CREATE_RELEASE = 'create_release';
    public const OP_CREATE_TAG = 'create_tag';
    public const OP_CREATE_ISSUE_COMMENT = 'create_issue_comment';

    /**
     * The inputs create_release pre-fills from an issue, read from the integration payload (Integrations D-002,
     * D-028). The repository, tag and target are site-specific and get no default.
     */
    public const RELEASE_INPUT_DEFAULTS = [
        'name' => '{resource.subject}',
        'body' => '{resource.description}',
    ];

    /**
     * The inputs create_issue_comment pre-fills from an issue: the comment text is the issue's description. The
     * repository and the GitHub issue number are site-specific.
     */
    public const COMMENT_INPUT_DEFAULTS = [
        'body' => '{resource.description}',
    ];

    /**
     * The App permissions the operations need, as permission:level (write covers read).
     */
    public const REQUIRED_PERMISSIONS = ['contents:write', 'issues:write', 'metadata:read'];

    private const CONCURRENCY_PER_CONNECTION = 2;

    /**
     * GitHub's primary limit for an App installation: 5,000 requests an hour.
     */
    private const RATE_LIMIT_CALLS = 5000;
    private const RATE_LIMIT_WINDOW_SECONDS = 3600;

    /**
     * An installation id is a 64-bit integer at most; a longer one gets the connection's own bucket.
     */
    private const MAX_INSTALLATION_ID_DIGITS = 20;

    private ?GuardedHttpClient $http;

    /**
     * @var callable|null
     */
    private $now;
    private ?GitHubApi $api = null;
    private ?GitHubAppAuth $auth = null;
    private ?GitHubOperations $operations = null;
    private ?GitHubFieldOptions $fieldOptions = null;
    private ?GitHubWebhooks $webhooks = null;

    /**
     * The registry builds it with no arguments; tests pass a guarded client on a mock handler and a clock.
     *
     * @param GuardedHttpClient|null $http Defaults to GuardedHttpClient::fromConfig(), built on first use
     * @param callable|null $now Returns the current Unix time; defaults to time()
     */
    public function __construct(?GuardedHttpClient $http = null, ?callable $now = null)
    {
        $this->http = $http;
        $this->now = $now;
    }

    /**
     * {@inheritdoc}
     */
    public function describe(): ConnectorDescription
    {
        return new ConnectorDescription(self::KEY, 'GitHub', self::VERSION, [self::AUTH_GITHUB_APP], [
            new ConfigField(self::FIELD_APP_ID, 'App ID'),
            new ConfigField(self::FIELD_PRIVATE_KEY, 'App private key (PEM)', 'text', true, true),
            new ConfigField(self::FIELD_INSTALLATION_ID, 'Installation ID'),
            new ConfigField(self::FIELD_WEBHOOK_SECRET, 'Webhook secret', 'string', false, true),
            new ConfigField(self::FIELD_OWNER, 'Default repository owner', 'string', false),
            new ConfigField(self::FIELD_REPOSITORY, 'Default repository name', 'string', false),
        ], self::REQUIRED_PERMISSIONS);
    }

    /**
     * {@inheritdoc}
     */
    public function operations(): array
    {
        $repository = [
            'owner' => [
                'type' => 'string',
                'title' => 'Owner',
                'description' => "The account that owns the repository. Defaults to the connection's owner",
                'x-options' => ['dependsOn' => []],
            ],
            'repository' => [
                'type' => 'string',
                'title' => 'Repository',
                'description' => "The repository's name. Defaults to the connection's repository",
                'x-options' => ['dependsOn' => ['owner']],
            ],
        ];
        $release = [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'integer'], 'tag_name' => ['type' => 'string'], 'html_url' => ['type' => 'string']],
            'required' => ['id', 'tag_name', 'html_url'],
        ];

        return [
            new OperationDescriptor(
                self::OP_CREATE_RELEASE,
                [
                    'type' => 'object',
                    'properties' => $repository + [
                        'tag_name' => ['type' => 'string'],
                        'name' => ['type' => 'string'],
                        'body' => ['type' => 'string'],
                        'target_commitish' => ['type' => 'string'],
                        'draft' => ['type' => 'boolean'],
                        'prerelease' => ['type' => 'boolean'],
                        'generate_release_notes' => ['type' => 'boolean'],
                    ],
                    'required' => ['tag_name'],
                ],
                $release,
                SideEffectClass::EXTERNAL_WRITE,
                [GitHubOperations::ALREADY_EXISTS],
                true,
                null,
                null,
                ['issue' => self::RELEASE_INPUT_DEFAULTS]
            ),
            new OperationDescriptor(
                self::OP_CREATE_TAG,
                [
                    'type' => 'object',
                    'properties' => $repository + [
                        'tag' => ['type' => 'string'],
                        'sha' => ['type' => 'string', 'description' => 'The full SHA of the commit to tag'],
                    ],
                    'required' => ['tag', 'sha'],
                ],
                [
                    'type' => 'object',
                    'properties' => ['ref' => ['type' => 'string'], 'sha' => ['type' => 'string']],
                    'required' => ['ref', 'sha'],
                ],
                SideEffectClass::EXTERNAL_WRITE,
                [GitHubOperations::ALREADY_EXISTS],
                true
            ),
            new OperationDescriptor(
                self::OP_CREATE_ISSUE_COMMENT,
                [
                    'type' => 'object',
                    'properties' => $repository + [
                        'issue_number' => ['type' => 'integer', 'minimum' => 1],
                        'body' => ['type' => 'string'],
                    ],
                    'required' => ['issue_number', 'body'],
                ],
                [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'integer'], 'html_url' => ['type' => 'string']],
                    'required' => ['id', 'html_url'],
                ],
                SideEffectClass::EXTERNAL_WRITE,
                [],
                false,
                null,
                null,
                ['issue' => self::COMMENT_INPUT_DEFAULTS]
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
     * The installation's bucket: connections to one installation share GitHub's limit. A connection without a numeric
     * installation id (of at most 20 digits) gets its own bucket (its calls are refused for it anyway).
     *
     * {@inheritdoc}
     */
    public function rateLimitKey(ConnectorConnection $connection): ?string
    {
        $id = trim((string) $connection->config(self::FIELD_INSTALLATION_ID, ''));

        return ctype_digit($id) && strlen($id) <= self::MAX_INSTALLATION_ID_DIGITS ? 'github-installation:' . $id : null;
    }

    /**
     * Two calls per connection at once, 5,000 calls an hour per installation; 5xx is retryable by the runtime's own
     * mapping and secondary rate limits are classed by GitHubApi.
     *
     * {@inheritdoc}
     */
    public function limits(): ConnectorLimits
    {
        return (new ConnectorLimits(3, 15, self::CONCURRENCY_PER_CONNECTION))
            ->withRateLimit(new RateLimit(self::RATE_LIMIT_CALLS, self::RATE_LIMIT_WINDOW_SECONDS));
    }

    /**
     * {@inheritdoc}
     */
    public function test(ConnectorConnection $connection): ConnectionTestResult
    {
        $auth = $this->auth();
        try {
            $installationId = $auth->installationId($connection);
            $response = $this->api()->send('GET', "/app/installations/{$installationId}", $auth->appToken($connection));
        } catch (ConnectorError $e) {
            if ($e->errorClass() === JobError::NEEDS_ATTENTION) {
                return new ConnectionTestResult(false, [], $e->getMessage());
            }
            throw $e;
        }
        if ($response->status() === 401) {
            return new ConnectionTestResult(false, [], 'GitHub refused the App token: check the App id and private key.');
        }
        if ($response->status() === 404) {
            return new ConnectionTestResult(false, [], "The GitHub App installation {$installationId} was not found.");
        }
        if (!$response->isSuccess()) {
            $error = $this->api()->failure($response, 'Reading the GitHub App installation');
            if ($error->errorClass() === JobError::NEEDS_ATTENTION || $error->errorClass() === JobError::NON_RETRYABLE) {
                return new ConnectionTestResult(false, [], $error->getMessage());
            }
            throw $error;
        }
        $missing = self::missingPermissions((array) ($response->body()['permissions'] ?? []));

        $owner = $connection->config(self::FIELD_OWNER);
        $repository = $connection->config(self::FIELD_REPOSITORY);
        if (($owner === null || $owner === '') && ($repository === null || $repository === '')) {
            return new ConnectionTestResult(true, $missing, $missing === [] ? 'The GitHub App installation is ready.' : 'The GitHub App installation lacks permissions.');
        }

        try {
            $path = $this->runner()->repositoryPath([], $connection);
            $repo = $this->api()->send('GET', $path, $auth->installationToken($connection));
        } catch (ConnectorError $e) {
            if ($e->errorClass() === JobError::NEEDS_ATTENTION || $e->errorClass() === JobError::NON_RETRYABLE) {
                return new ConnectionTestResult(false, $missing, $e->getMessage());
            }
            throw $e;
        }
        if ($repo->status() === 404 || $repo->status() === 403) {
            return new ConnectionTestResult(false, $missing, "The GitHub App installation cannot access {$owner}/{$repository}.");
        }
        if (!$repo->isSuccess()) {
            $error = $this->api()->failure($repo, 'Reading the default repository');
            if ($error->errorClass() === JobError::NEEDS_ATTENTION || $error->errorClass() === JobError::NON_RETRYABLE) {
                return new ConnectionTestResult(false, $missing, $error->getMessage());
            }
            throw $error;
        }

        return new ConnectionTestResult(true, $missing, $missing === [] ? "The GitHub App installation can reach {$owner}/{$repository}." : 'The GitHub App installation lacks permissions.');
    }

    /**
     * {@inheritdoc}
     */
    public function execute(string $operation, array $input, ExecutionContext $context): OperationResult
    {
        $connection = $context->connection();
        switch ($operation) {
            case self::OP_CREATE_RELEASE:
                return $this->runner()->createRelease($input, $connection);
            case self::OP_CREATE_TAG:
                return $this->runner()->createTag($input, $connection);
            case self::OP_CREATE_ISSUE_COMMENT:
                return $this->runner()->createIssueComment($input, $connection);
            default:
                throw ConnectorError::nonRetryable('The GitHub connector has no operation ' . var_export($operation, true) . '.');
        }
    }

    /**
     * The owners and repositories the connection's installation can reach, for every operation (GitHubFieldOptions).
     *
     * {@inheritdoc}
     */
    public function fieldOptions(ConnectorConnection $connection, string $operation, string $field, array $context): array
    {
        return $this->fieldChoices()->options($connection, $field, $context);
    }

    /**
     * {@inheritdoc}
     */
    public function preview(string $operation, array $input, ExecutionContext $context): RequestPreview
    {
        $connection = $context->connection();

        return $this->api()->preview($this->runner()->request($operation, $input, $connection), $connection->secretValues());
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
     * The required permissions the installation's permissions do not cover.
     *
     * @param array $granted Permission levels by name, e.g. ['contents' => 'write']
     * @return string[]
     */
    private static function missingPermissions(array $granted): array
    {
        $missing = [];
        foreach (self::REQUIRED_PERMISSIONS as $required) {
            [$name, $level] = explode(':', $required);
            $has = $granted[$name] ?? null;
            if ($has !== 'write' && ($level === 'write' || $has !== 'read')) {
                $missing[] = $required;
            }
        }

        return $missing;
    }

    private function webhooks(): GitHubWebhooks
    {
        if ($this->webhooks === null) {
            $this->webhooks = new GitHubWebhooks();
        }

        return $this->webhooks;
    }

    private function api(): GitHubApi
    {
        if ($this->api === null) {
            $this->api = new GitHubApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits(), $this->now);
        }

        return $this->api;
    }

    private function auth(): GitHubAppAuth
    {
        if ($this->auth === null) {
            $this->auth = new GitHubAppAuth($this->api(), new GitHubAppJwt($this->now), $this->now);
        }

        return $this->auth;
    }

    private function fieldChoices(): GitHubFieldOptions
    {
        if ($this->fieldOptions === null) {
            // A short timeout: the editor waits for the choices (Integrations D-026).
            $api = new GitHubApi($this->http ?? GuardedHttpClient::fromConfig(), $this->limits()->forFieldOptions(), $this->now);
            // The token exchange gets the short timeout too; its kept token lives in this auth only.
            $this->fieldOptions = new GitHubFieldOptions($api, new GitHubAppAuth($api, new GitHubAppJwt($this->now), $this->now));
        }

        return $this->fieldOptions;
    }

    private function runner(): GitHubOperations
    {
        if ($this->operations === null) {
            $this->operations = new GitHubOperations($this->api(), $this->auth());
        }

        return $this->operations;
    }
}
