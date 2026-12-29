<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Connectors\GitHub\GitHubAppJwt;
use Gaia\Libraries\Integrations\Connectors\GitHub\GitHubConnector;
use Gaia\Libraries\Integrations\Connectors\GitHub\GitHubWebhooks;
use Gaia\Libraries\Integrations\ExecutionContext;
use Gaia\Libraries\Integrations\Http\DestinationPolicy;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\Http\HostResolver;
use Gaia\Libraries\Integrations\Http\HttpLimits;
use Gaia\Libraries\Integrations\WebhookContext;
use Gaia\Libraries\Integrations\WebhookRequest;
use Gaia\Libraries\Telemetry\LogRedactor;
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
 * The GitHub connector against recorded GitHub responses (fixtures/github), with no live calls: the App JWT, the
 * installation token exchange and its reuse, the three operations and their already_exists outcome, the error classes
 * (secondary rate limits included) and the read-only connection test.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class GitHubConnectorTest extends TestCase
{
    const FIXTURES = __DIR__ . '/fixtures/github/';
    const NOW = 1797328800; // 2026-12-15T10:00:00Z; the recorded token expires an hour later
    const TOKEN = 'ghs_16C7e42F292c6912E7710c838347Ae178B4a';
    const SHA = 'aa218f56b14c9653891f9e74264a383fa43fefbd';

    /**
     * @var string|null A PEM private key made once for the class
     */
    private static $privateKey;

    /**
     * @var string|null Its public key
     */
    private static $publicKey;

    /**
     * Requests the mock handler received.
     *
     * @var array
     */
    private $history = [];

    /**
     * @var int The test clock
     */
    private $now = self::NOW;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        self::$privateKey = $pem;
        self::$publicKey = openssl_pkey_get_details($key)['key'];
    }

    public function testTheRegistryResolvesGitHubVersionOne()
    {
        $registry = ConnectorRegistry::fromFile();

        $connector = $registry->get('github', '1');

        $this->assertInstanceOf(GitHubConnector::class, $connector);
        $description = $connector->describe();
        $this->assertSame(['github_app'], $description->authTypes());
        $this->assertSame(['privateKey', 'webhookSecret'], $description->secretFieldNames());
        $this->assertSame(['appId', 'privateKey', 'installationId', 'webhookSecret', 'owner', 'repository'], array_keys($description->configFields()));
        foreach (['create_release', 'create_tag', 'create_issue_comment'] as $name) {
            $this->assertSame(SideEffectClass::EXTERNAL_WRITE, $registry->operation('github', '1', $name)->sideEffect());
        }
        $this->assertTrue($registry->operation('github', '1', 'create_release')->declaresOutcome('already_exists'));
        $this->assertTrue($registry->operation('github', '1', 'create_tag')->declaresOutcome('already_exists'));
        $this->assertSame(2, $connector->limits()->concurrencyPerConnection());
    }

    /**
     * Integrations D-011: 5,000 calls an hour per installation; connections to one installation share its bucket, and a
     * connection without a usable installation id gets its own.
     */
    public function testDeclaresTheInstallationsHourlyLimitAndItsBucket()
    {
        $connector = new GitHubConnector();
        $limit = $connector->limits()->rateLimit();
        $this->assertSame([5000, 3600, 5000], [$limit->calls(), $limit->windowSeconds(), $limit->burst()]);
        $this->assertSame('github-installation:42', $connector->rateLimitKey(new ConnectorConnection('a', ['installationId' => ' 42 '])));
        $this->assertSame('github-installation:42', $connector->rateLimitKey(new ConnectorConnection('b', ['installationId' => 42])));
        $this->assertSame('github-installation:' . str_repeat('9', 20), $connector->rateLimitKey(new ConnectorConnection('c', ['installationId' => str_repeat('9', 20)])));
        foreach (['', 'abc', '-1', '4.2', str_repeat('9', 21)] as $id) {
            $this->assertNull($connector->rateLimitKey(new ConnectorConnection('d', ['installationId' => $id])), $id);
        }
        $this->assertNull($connector->rateLimitKey(new ConnectorConnection('e')));
    }

    public function testSignsAnRs256AppJwtThatThePublicKeyVerifies()
    {
        $jwt = (new GitHubAppJwt(function () {
            return self::NOW;
        }))->sign('123456', self::$privateKey);

        [$header, $payload, $signature] = explode('.', $jwt);
        $this->assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode(self::base64UrlDecode($header), true));
        $this->assertSame(['iat' => self::NOW - 60, 'exp' => self::NOW + 540, 'iss' => '123456'], json_decode(self::base64UrlDecode($payload), true));
        $this->assertSame(1, openssl_verify("{$header}.{$payload}", self::base64UrlDecode($signature), self::$publicKey, OPENSSL_ALGO_SHA256));
    }

    public function testCreatesAReleaseWithAnInstallationToken()
    {
        $connector = $this->connector([$this->recorded(201, 'access_token'), $this->recorded(201, 'release')]);

        $result = $connector->execute('create_release', ['tag_name' => 'v1.0.0', 'name' => 'v1.0.0', 'draft' => false], $this->context());

        $this->assertFalse($result->isBusinessOutcome());
        $this->assertSame(['id' => 1, 'tag_name' => 'v1.0.0', 'html_url' => 'https://github.com/projects4me/sandbox/releases/tag/v1.0.0'], $result->output());
        [$exchange, $create] = $this->requests();
        $this->assertSame('POST', $exchange->getMethod());
        $this->assertSame('https://api.github.com/app/installations/45678901/access_tokens', (string) $exchange->getUri());
        $this->assertJwtSignedByTheApp($exchange);
        $this->assertSame('POST', $create->getMethod());
        $this->assertSame('https://api.github.com/repos/projects4me/sandbox/releases', (string) $create->getUri());
        $this->assertSame('Bearer ' . self::TOKEN, $create->getHeaderLine('Authorization'));
        $this->assertSame('application/vnd.github+json', $create->getHeaderLine('Accept'));
        $this->assertSame('2022-11-28', $create->getHeaderLine('X-GitHub-Api-Version'));
        $this->assertSame(['tag_name' => 'v1.0.0', 'name' => 'v1.0.0', 'draft' => false], json_decode((string) $create->getBody(), true));
    }

    public function testReusesTheInstallationTokenWhileValidAndRenewsItNearExpiry()
    {
        $connector = $this->connector([
            $this->recorded(201, 'access_token'),
            $this->recorded(201, 'comment'),
            $this->recorded(201, 'comment'),
            $this->recorded(201, 'access_token'),
            $this->recorded(201, 'comment'),
        ]);
        $input = ['issue_number' => 7, 'body' => 'Released v1.0.0'];

        $connector->execute('create_issue_comment', $input, $this->context());
        $this->now = self::NOW + 3500 - 61;
        $connector->execute('create_issue_comment', $input, $this->context());
        $this->now = self::NOW + 3600 - 60;
        $connector->execute('create_issue_comment', $input, $this->context());

        $paths = array_map(function (Request $request) {
            return $request->getUri()->getPath();
        }, $this->requests());
        $exchange = '/app/installations/45678901/access_tokens';
        $comments = '/repos/projects4me/sandbox/issues/7/comments';
        $this->assertSame([$exchange, $comments, $comments, $exchange, $comments], $paths);
    }

    public function testAnExistingReleaseIsTheAlreadyExistsOutcome()
    {
        $connector = $this->connector([
            $this->recorded(201, 'access_token'),
            $this->recorded(422, 'release_already_exists'),
            $this->recorded(200, 'release'),
        ]);

        $result = $connector->execute('create_release', ['tag_name' => 'v1.0.0'], $this->context());

        $this->assertSame('already_exists', $result->businessOutcome());
        $this->assertSame(1, $result->output()['id']);
        $lookup = $this->requests()[2];
        $this->assertSame('GET', $lookup->getMethod());
        $this->assertSame('/repos/projects4me/sandbox/releases/tags/v1.0.0', $lookup->getUri()->getPath());
    }

    public function testAnExistingDraftReleaseIsAlreadyExistsWithItsTag()
    {
        $connector = $this->connector([
            $this->recorded(201, 'access_token'),
            $this->recorded(422, 'release_already_exists'),
            $this->recorded(404, 'not_found'),
        ]);

        $result = $connector->execute('create_release', ['tag_name' => 'v1.0.0'], $this->context());

        $this->assertSame('already_exists', $result->businessOutcome());
        $this->assertSame(['tag_name' => 'v1.0.0'], $result->output());
    }

    public function testCreatesATagAndAnExistingTagIsAlreadyExists()
    {
        $connector = $this->connector([$this->recorded(201, 'access_token'), $this->recorded(201, 'ref'), $this->recorded(422, 'ref_already_exists'), $this->recorded(200, 'ref')]);
        $input = ['tag' => 'v1.0.0', 'sha' => self::SHA, 'owner' => 'projects4me', 'repository' => 'other'];

        $created = $connector->execute('create_tag', $input, $this->context());
        $again = $connector->execute('create_tag', $input, $this->context());

        $this->assertSame(['ref' => 'refs/tags/v1.0.0', 'sha' => self::SHA], $created->output());
        $this->assertSame('already_exists', $again->businessOutcome());
        $this->assertSame(['ref' => 'refs/tags/v1.0.0', 'sha' => self::SHA], $again->output());
        $create = $this->requests()[1];
        $this->assertSame('/repos/projects4me/other/git/refs', $create->getUri()->getPath());
        $this->assertSame(['ref' => 'refs/tags/v1.0.0', 'sha' => self::SHA], json_decode((string) $create->getBody(), true));
        $this->assertSame('/repos/projects4me/other/git/ref/tags/v1.0.0', $this->requests()[3]->getUri()->getPath());
    }

    public function testATagThatExistsAtAnotherCommitIsRefused()
    {
        $connector = $this->connector([$this->recorded(201, 'access_token'), $this->recorded(422, 'ref_already_exists'), $this->recorded(200, 'ref')]);

        $error = $this->failure(function () use ($connector) {
            $connector->execute('create_tag', ['tag' => 'v1.0.0', 'sha' => str_repeat('b', 40)], $this->context());
        });

        $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass());
        $this->assertStringContainsString('another commit', $error->getMessage());
    }

    public function testCommentsOnAnIssue()
    {
        $connector = $this->connector([$this->recorded(201, 'access_token'), $this->recorded(201, 'comment')]);

        $result = $connector->execute('create_issue_comment', ['issue_number' => 7, 'body' => 'Released v1.0.0'], $this->context());

        $this->assertSame(['id' => 1001, 'html_url' => 'https://github.com/projects4me/sandbox/issues/7#issuecomment-1001'], $result->output());
        $this->assertSame(['body' => 'Released v1.0.0'], json_decode((string) $this->requests()[1]->getBody(), true));
    }

    /**
     * Each operation's preview is the request execute sends (Integrations D-010), with the token masked, and is built
     * without any HTTP call: no token exchange either.
     */
    public function testPreviewOfEachOperationIsTheRequestExecuteSends()
    {
        $cases = [
            ['create_release', ['tag_name' => 'v1.0.0', 'name' => 'v1.0.0', 'draft' => false, 'generate_release_notes' => true], 'release'],
            ['create_tag', ['tag' => 'v1.0.0', 'sha' => self::SHA, 'owner' => 'projects4me', 'repository' => 'other'], 'ref'],
            ['create_issue_comment', ['issue_number' => 7, 'body' => 'Released v1.0.0'], 'comment'],
        ];
        foreach ($cases as [$operation, $input, $fixture]) {
            $this->connector([$this->recorded(201, 'access_token'), $this->recorded(201, $fixture)])->execute($operation, $input, $this->context());
            $sent = $this->requests()[1];

            $preview = $this->connector([])->preview($operation, $input, $this->context());

            $this->assertSame([], $this->requests(), "{$operation} previews without a call");
            $this->assertSame($sent->getMethod(), $preview->method(), $operation);
            $this->assertSame((string) $sent->getUri(), $preview->url(), $operation);
            $this->assertSame(json_decode((string) $sent->getBody(), true), $preview->body(), $operation);
            $this->assertSame([
                'Accept' => $sent->getHeaderLine('Accept'),
                'Authorization' => 'Bearer ' . LogRedactor::MASK,
                'X-GitHub-Api-Version' => $sent->getHeaderLine('X-GitHub-Api-Version'),
            ], $preview->headers(), $operation);
            $this->assertStringNotContainsString(self::TOKEN, json_encode($preview->toArray()), $operation);
        }
    }

    /**
     * A connection's secret value is masked wherever the input put it.
     */
    public function testPreviewMasksTheConnectionsSecrets()
    {
        $preview = $this->connector([])->preview('create_issue_comment', ['issue_number' => 7, 'body' => 'the secret is whsec-value'], $this->context(['webhookSecret' => 'whsec-value']));

        $this->assertSame(['body' => 'the secret is ' . LogRedactor::MASK], $preview->body());
    }

    public function testBadInputFailsNonRetryableWithoutACall()
    {
        $cases = [
            ['create_issue_comment', ['issue_number' => '7', 'body' => 'x'], []],
            ['create_issue_comment', ['issue_number' => 7, 'body' => ''], []],
            ['create_release', [], []],
            ['create_release', ['tag_name' => 'v1', 'draft' => 'yes'], []],
            ['create_tag', ['tag' => 'v1', 'sha' => 'main'], []],
            ['create_release', ['tag_name' => 'v1', 'owner' => '../admin'], []],
            ['create_release', ['tag_name' => 'v1', 'repository' => "sandbox\n"], []],
            ['create_release', ['tag_name' => "v1\n"], []],
            ['create_tag', ['tag' => 'a b', 'sha' => self::SHA], []],
            ['create_tag', ['tag' => 'a..b', 'sha' => self::SHA], []],
            ['create_release', ['tag_name' => 'v1'], ['owner' => null, 'repository' => null]],
            ['delete_repository', [], []],
        ];
        foreach ($cases as [$operation, $input, $config]) {
            $connector = $this->connector([]);
            $error = $this->failure(function () use ($connector, $operation, $input, $config) {
                $connector->execute($operation, $input, $this->context($config));
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass(), $operation . ' ' . json_encode($input));
            $this->assertSame([], $this->requests());
            $previewError = $this->failure(function () use ($connector, $operation, $input, $config) {
                $connector->preview($operation, $input, $this->context($config));
            });
            $this->assertSame($error->getMessage(), $previewError->getMessage(), 'preview ' . $operation . ' ' . json_encode($input));
        }
    }

    public function testClassesGitHubFailures()
    {
        $cases = [
            'secondary limit with Retry-After' => [new Response(403, ['Retry-After' => '30'], self::body('secondary_rate_limit')), JobError::RATE_LIMITED, '30'],
            'secondary limit without headers' => [$this->recorded(403, 'secondary_rate_limit'), JobError::RATE_LIMITED, '60'],
            'primary limit exhausted' => [new Response(403, ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) (self::NOW + 120)], '{"message":"API rate limit exceeded"}'), JobError::RATE_LIMITED, '120'],
            'too many requests' => [new Response(429, ['Retry-After' => '5']), JobError::RATE_LIMITED, '5'],
            'server error' => [new Response(502, [], '{"message":"Server Error"}'), JobError::RETRYABLE, null],
            'html gateway error' => [new Response(502, [], '<html>Bad Gateway</html>'), JobError::RETRYABLE, null],
            'garbage Retry-After' => [new Response(403, ['Retry-After' => 'soon'], self::body('secondary_rate_limit')), JobError::RATE_LIMITED, '60'],
            'forbidden' => [new Response(403, [], '{"message":"Resource not accessible by integration"}'), JobError::NEEDS_ATTENTION, null],
            'not found' => [$this->recorded(404, 'not_found'), JobError::NON_RETRYABLE, null],
            'unreadable' => [new Response(200, [], '<html>'), JobError::NON_RETRYABLE, null],
            'network' => [new ConnectException('reset', new Request('POST', 'https://api.github.com')), JobError::RETRYABLE, null],
        ];
        foreach ($cases as $name => [$response, $class, $retryAfter]) {
            $connector = $this->connector([$this->recorded(201, 'access_token'), $response]);
            $error = $this->failure(function () use ($connector) {
                $connector->execute('create_issue_comment', ['issue_number' => 7, 'body' => 'x'], $this->context());
            });
            $this->assertSame($class, $error->errorClass(), $name);
            $this->assertSame($retryAfter, $error->retryAfter(), $name);
        }
    }

    public function testTokenExchangeFailuresNeedAttention()
    {
        foreach ([[401, 'bad_credentials'], [404, 'not_found']] as [$status, $fixture]) {
            $connector = $this->connector([$this->recorded($status, $fixture)]);
            $error = $this->failure(function () use ($connector) {
                $connector->execute('create_issue_comment', ['issue_number' => 7, 'body' => 'x'], $this->context());
            });
            $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass(), (string) $status);
        }
    }

    public function testConnectionTestPassesReadingOnly()
    {
        $connector = $this->connector([$this->recorded(200, 'installation'), $this->recorded(201, 'access_token'), $this->recorded(200, 'repository')]);

        $result = $connector->test($this->connection());

        $this->assertTrue($result->passed(), $result->message());
        [$installation, $exchange, $repository] = $this->requests();
        $this->assertSame('GET', $installation->getMethod());
        $this->assertSame('/app/installations/45678901', $installation->getUri()->getPath());
        $this->assertJwtSignedByTheApp($installation);
        $this->assertSame('/app/installations/45678901/access_tokens', $exchange->getUri()->getPath());
        $this->assertSame('GET', $repository->getMethod());
        $this->assertSame('/repos/projects4me/sandbox', $repository->getUri()->getPath());
    }

    public function testConnectionTestReportsMissingPermissions()
    {
        $connector = $this->connector([$this->recorded(200, 'installation_read_only')]);

        $result = $connector->test($this->connection(['owner' => null, 'repository' => null]));

        $this->assertTrue($result->credentialsValid());
        $this->assertFalse($result->passed());
        $this->assertSame(['contents:write', 'issues:write'], $result->missingScopes());
    }

    public function testConnectionTestFailsOnBadCredentialsOrAnUnreachableRepository()
    {
        $cases = [
            'bad key' => [[], ['privateKey' => 'not a key']],
            'no installation id' => [[], ['installationId' => '']],
            'bad app token' => [[$this->recorded(401, 'bad_credentials')], []],
            'uninstalled' => [[$this->recorded(404, 'not_found')], []],
            'suspended' => [[new Response(403, [], '{"message":"This installation has been suspended"}')], []],
            'no repository access' => [[$this->recorded(200, 'installation'), $this->recorded(201, 'access_token'), $this->recorded(404, 'not_found')], []],
        ];
        foreach ($cases as $name => [$queue, $overrides]) {
            $result = $this->connector($queue)->test($this->connection($overrides));
            $this->assertFalse($result->passed(), $name);
            $this->assertNotSame('', $result->message(), $name);
            $this->assertStringNotContainsString('BEGIN', $result->message(), $name);
        }
    }

    public function testConnectionTestRaisesWhenGitHubCannotBeAsked()
    {
        $connector = $this->connector([new Response(503, [], '{"message":"Unavailable"}')]);

        $error = $this->failure(function () use ($connector) {
            $connector->test($this->connection());
        });

        $this->assertSame(JobError::RETRYABLE, $error->errorClass());
    }

    public function testDeclaresDeploymentStatusReleaseAndPushDeliveries()
    {
        $types = array_map(function ($trigger) {
            return $trigger->eventType();
        }, $this->connector([])->triggers());

        $this->assertSame(['deployment_status', 'release', 'push'], $types);
    }

    public function testVerifiesADeliverySignedWithTheWebhookSecret()
    {
        $connector = $this->connector([]);
        $body = self::body('webhook_release');

        $this->assertTrue($connector->verifyWebhook($this->delivery($body), new WebhookContext($this->connection())));
        $this->assertSame([], $this->requests(), 'verification calls nothing');
    }

    public function testRefusesAnUnsignedTamperedOrWronglySignedDelivery()
    {
        $connector = $this->connector([]);
        $body = self::body('webhook_release');
        $cases = [
            'no signature' => new WebhookRequest(['X-GitHub-Event' => 'release', 'X-GitHub-Delivery' => 'd-1'], $body),
            'tampered body' => $this->delivery($body, ['body' => str_replace('v1.0.0', 'v6.6.6', $body)]),
            'other secret' => $this->delivery($body, ['secret' => 'not-whsec']),
            'sha1 form' => $this->delivery($body, ['signature' => 'sha1=' . hash_hmac('sha1', $body, 'whsec')]),
        ];
        foreach ($cases as $name => $request) {
            $this->assertFalse($connector->verifyWebhook($request, new WebhookContext($this->connection())), $name);
        }
        $this->assertFalse(
            $connector->verifyWebhook($this->delivery($body), new WebhookContext($this->connection(['webhookSecret' => '']))),
            'a connection without a webhook secret verifies nothing'
        );
    }

    public function testReadsTheDeliveryIdTypeAndPayload()
    {
        $event = $this->connector([])->parseWebhook($this->delivery(self::body('webhook_release')), $this->connection());

        $this->assertSame('72d3162e-cc78-11e3-81ab-4c9367dc0958', $event->deliveryId());
        $this->assertSame('release', $event->eventType());
        $this->assertSame('v1.0.0', $event->payload()['release']['tag_name']);
    }

    public function testADeliveryWithoutItsHeadersOrAJsonObjectBodyIsUnreadable()
    {
        $connector = $this->connector([]);
        $body = self::body('webhook_release');
        $cases = [
            'no delivery id' => new WebhookRequest(['X-GitHub-Event' => 'release'], $body),
            'no event type' => new WebhookRequest(['X-GitHub-Delivery' => 'd-1'], $body),
            'not JSON' => new WebhookRequest(['X-GitHub-Event' => 'release', 'X-GitHub-Delivery' => 'd-1'], 'payload=%7B%7D'),
            'a JSON list' => new WebhookRequest(['X-GitHub-Event' => 'release', 'X-GitHub-Delivery' => 'd-1'], '[1,2]'),
            'an empty JSON list' => new WebhookRequest(['X-GitHub-Event' => 'release', 'X-GitHub-Delivery' => 'd-1'], '[]'),
        ];
        foreach ($cases as $name => $request) {
            $error = $this->failure(function () use ($connector, $request) {
                $connector->parseWebhook($request, $this->connection());
            });
            $this->assertSame(JobError::NON_RETRYABLE, $error->errorClass(), $name);
        }
    }

    /**
     * A release delivery as GitHub sends it, signed with the connection's webhook secret unless overridden.
     *
     * @param string $body
     * @param array $overrides body, secret or signature
     * @return WebhookRequest
     */
    private function delivery(string $body, array $overrides = []): WebhookRequest
    {
        $signature = $overrides['signature'] ?? GitHubWebhooks::signature($body, $overrides['secret'] ?? 'whsec');

        return new WebhookRequest([
            'X-GitHub-Event' => 'release',
            'X-GitHub-Delivery' => '72d3162e-cc78-11e3-81ab-4c9367dc0958',
            'X-Hub-Signature-256' => $signature,
            'Content-Type' => 'application/json',
        ], $overrides['body'] ?? $body);
    }

    public function testListsTheOwnersTheInstallationCanReach()
    {
        $connector = $this->connector([$this->recorded(201, 'access_token'), $this->recorded(200, 'installation_repositories')]);

        $options = $connector->fieldOptions($this->connection(), 'create_release', 'owner', []);

        $this->assertSame([['octocat', 'octocat'], ['projects4me', 'projects4me']], $this->pairs($options));
        $list = $this->requests()[1];
        $this->assertSame('/installation/repositories', $list->getUri()->getPath());
        $this->assertSame('per_page=100&page=1', $list->getUri()->getQuery());
        $this->assertSame('Bearer ' . self::TOKEN, $list->getHeaderLine('Authorization'));
    }

    public function testListsTheRepositoriesOfTheOwnerInContext()
    {
        $connector = $this->connector([$this->recorded(201, 'access_token'), $this->recorded(200, 'installation_repositories')]);

        $options = $connector->fieldOptions($this->connection(), 'create_tag', 'repository', ['owner' => 'octocat']);

        $this->assertSame([['dotfiles', 'dotfiles'], ['Hello-World', 'Hello-World']], $this->pairs($options));
    }

    public function testRefusesAFieldItHasNoChoicesFor()
    {
        $connector = $this->connector([]);

        $error = $this->failure(function () use ($connector) {
            $connector->fieldOptions($this->connection(), 'create_tag', 'tag', []);
        });

        $this->assertSame([], $this->requests());
        $this->assertStringContainsString('no choices', $error->getMessage());
    }

    public function testReadsPastTheFirstPageOfRepositories()
    {
        $template = json_decode(self::body('installation_repositories'), true)['repositories'][0];
        $page = [];
        for ($i = 1; $i <= 100; $i++) {
            $page[] = ['name' => sprintf('repo-%03d', $i)] + $template;
        }
        $last = [['name' => 'repo-101', 'owner' => ['login' => 'projects4me']]];
        $json = function (array $repositories) {
            return new Response(200, ['Content-Type' => 'application/json'], json_encode(['total_count' => 101, 'repositories' => $repositories]));
        };
        $connector = $this->connector([$this->recorded(201, 'access_token'), $json($page), $json($last)]);

        $options = $connector->fieldOptions($this->connection(), 'create_release', 'repository', ['owner' => 'projects4me']);

        $this->assertCount(101, $options);
        $this->assertSame('repo-101', $options[100]->value());
        $requests = $this->requests();
        $this->assertCount(3, $requests);
        $this->assertSame('per_page=100&page=2', $requests[2]->getUri()->getQuery());
    }

    public function testAnEmptyOwnerHasNoRepositoryChoices()
    {
        $connector = $this->connector([$this->recorded(201, 'access_token'), $this->recorded(200, 'installation_repositories')]);

        $this->assertSame([], $connector->fieldOptions($this->connection(), 'create_release', 'repository', []));
        $this->assertSame([], $connector->fieldOptions($this->connection(), 'create_release', 'repository', ['owner' => '']));
        $this->assertSame([], $connector->fieldOptions($this->connection(), 'create_release', 'repository', ['owner' => 'nobody']));
    }

    public function testAnInstallationWithoutRepositoriesHasNoChoices()
    {
        $connector = $this->connector([$this->recorded(201, 'access_token'), new Response(200, [], '{"total_count":0,"repositories":[]}')]);

        $this->assertSame([], $connector->fieldOptions($this->connection(), 'create_release', 'owner', []));
    }

    public function testListingRepositoriesFailsWithTheRemotesErrorClass()
    {
        $connector = $this->connector([$this->recorded(201, 'access_token'), $this->recorded(401, 'bad_credentials')]);

        $error = $this->failure(function () use ($connector) {
            $connector->fieldOptions($this->connection(), 'create_release', 'owner', []);
        });

        $this->assertSame(JobError::NEEDS_ATTENTION, $error->errorClass());
    }

    public function testTheOperationsMarkOwnerAndRepositoryAsChoices()
    {
        $registry = ConnectorRegistry::fromFile();

        foreach (['create_release', 'create_tag', 'create_issue_comment'] as $name) {
            $descriptor = $registry->operation('github', '1', $name);
            $this->assertSame(['owner' => [], 'repository' => ['owner']], $descriptor->optionFields());
            $properties = $descriptor->inputSchema()['properties'];
            $this->assertSame('Owner', $properties['owner']['title']);
            $this->assertSame('Repository', $properties['repository']['title']);
        }
    }

    /**
     * @param \Gaia\Libraries\Integrations\FieldOption[] $options
     * @return array
     */
    private function pairs(array $options): array
    {
        return array_map(function ($option) {
            return [$option->value(), $option->label()];
        }, $options);
    }

    /**
     * A connector on a mock handler, with api.github.com resolving to a public address and the test clock.
     *
     * @param array $queue Responses or exceptions, in order
     * @return GitHubConnector
     */
    private function connector(array $queue): GitHubConnector
    {
        $this->history = [];
        $this->now = self::NOW;
        $handler = Middleware::history($this->history)(new MockHandler($queue));
        $resolver = new class implements HostResolver {
            public function resolve(string $host): array
            {
                return $host === 'api.github.com' ? ['140.82.112.6'] : [];
            }
        };
        $http = new GuardedHttpClient(new DestinationPolicy(), $resolver, new HttpLimits(), $handler, new Di());

        return new GitHubConnector($http, function () {
            return $this->now;
        });
    }

    private function connection(array $overrides = []): ConnectorConnection
    {
        $values = array_merge([
            'appId' => '123456',
            'installationId' => '45678901',
            'owner' => 'projects4me',
            'repository' => 'sandbox',
            'privateKey' => self::$privateKey,
            'webhookSecret' => 'whsec',
        ], $overrides);
        $secrets = array_intersect_key($values, array_flip(['privateKey', 'webhookSecret']));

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

    private function assertJwtSignedByTheApp(Request $request): void
    {
        $this->assertSame(1, preg_match('/^Bearer ([^.]+)\.([^.]+)\.([^.]+)$/', $request->getHeaderLine('Authorization'), $parts));
        $this->assertSame('123456', json_decode(self::base64UrlDecode($parts[2]), true)['iss']);
        $this->assertSame(1, openssl_verify("{$parts[1]}.{$parts[2]}", self::base64UrlDecode($parts[3]), self::$publicKey, OPENSSL_ALGO_SHA256));
    }

    private static function base64UrlDecode(string $segment): string
    {
        return (string) base64_decode(strtr($segment, '-_', '+/'));
    }
}
