<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\GitHub;

use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\ConnectorLimits;
use Gaia\Libraries\Integrations\Http\BlockedDestinationError;
use Gaia\Libraries\Integrations\Http\GuardedHttpClient;
use Gaia\Libraries\Integrations\Http\HttpNetworkError;
use Gaia\Libraries\Integrations\Http\HttpTimeoutError;
use Gaia\Libraries\Integrations\Http\ResponseLimitError;
use Gaia\Libraries\Integrations\RequestPreview;
use Gaia\Libraries\Telemetry\LogRedactor;

/**
 * The GitHub REST API transport: sends one call to api.github.com through the guarded client with GitHub's media type
 * and API version, reads the JSON answer and classes failures (Integrations D-001, Runtime D-003).
 *
 * Classing, beyond ConnectorError::fromHttpStatus: a 403 or 429 that carries Retry-After, or an exhausted primary
 * limit (x-ratelimit-remaining 0 with x-ratelimit-reset), is rate limited for that long; a 403 that names a secondary
 * rate limit without either header waits 60 s, as GitHub asks. Network failures and timeouts are retryable; a
 * blocked destination or an oversized answer is not.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\GitHub
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class GitHubApi
{
    public const BASE_URL = 'https://api.github.com';
    public const API_VERSION = '2022-11-28';
    public const SECONDARY_LIMIT_WAIT_SECONDS = '60';

    private GuardedHttpClient $http;
    private ConnectorLimits $limits;

    /**
     * @var callable(): int
     */
    private $now;

    /**
     * @param GuardedHttpClient $http
     * @param ConnectorLimits $limits The connector's limits: timeouts and extra retryable statuses
     * @param callable|null $now Returns the current Unix time; defaults to time()
     */
    public function __construct(GuardedHttpClient $http, ConnectorLimits $limits, ?callable $now = null)
    {
        $this->http = $http;
        $this->limits = $limits;
        $this->now = $now ?? 'time';
    }

    /**
     * Send one call and return its response, whatever its status.
     *
     * @param string $method
     * @param string $path Starting with /, its variable segments already encoded
     * @param string $bearer The App JWT or the installation token
     * @param array|null $json The request body
     * @return GitHubResponse
     * @throws ConnectorError When the call could not be made or its answer cannot be read
     */
    public function send(string $method, string $path, string $bearer, ?array $json = null): GitHubResponse
    {
        $options = ['headers' => self::headers($bearer)];
        if ($json !== null) {
            $options['json'] = $json;
        }
        try {
            $response = $this->http->send($method, self::BASE_URL . $path, $options, [
                'connectTimeoutSeconds' => $this->limits->connectTimeoutSeconds(),
                'timeoutSeconds' => $this->limits->totalTimeoutSeconds(),
            ]);
        } catch (HttpTimeoutError | HttpNetworkError $e) {
            throw ConnectorError::retryable("GitHub could not be reached: {$e->getMessage()}", $e);
        } catch (BlockedDestinationError | ResponseLimitError $e) {
            throw ConnectorError::nonRetryable("The GitHub call was refused: {$e->getMessage()}", $e);
        }

        $raw = (string) $response->getBody();
        $body = [];
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) && $response->getStatusCode() < 300) {
                throw ConnectorError::nonRetryable("GitHub answered {$method} {$path} with a body that is not JSON.", null, $response->getStatusCode());
            }
            // An error page (an HTML 502 from GitHub's edge) is classed by its status, not refused as unreadable.
            $body = is_array($decoded) ? $decoded : [];
        }
        $headers = [];
        foreach (['retry-after', 'x-ratelimit-remaining', 'x-ratelimit-reset'] as $name) {
            if ($response->hasHeader($name)) {
                $headers[$name] = $response->getHeaderLine($name);
            }
        }

        return new GitHubResponse($response->getStatusCode(), $body, $headers);
    }

    /**
     * Send one call an operation built and return its response, whatever its status.
     *
     * @param GitHubRequest $request
     * @param string $bearer The installation token
     * @return GitHubResponse
     * @throws ConnectorError When the call could not be made or its answer cannot be read
     */
    public function sendRequest(GitHubRequest $request, string $bearer): GitHubResponse
    {
        return $this->send($request->method(), $request->path(), $bearer, $request->body());
    }

    /**
     * What sendRequest would send, with the bearer masked and the connection's secrets masked; sends nothing.
     *
     * @param GitHubRequest $request
     * @param string[] $secrets The connection's secret values
     * @return RequestPreview
     */
    public function preview(GitHubRequest $request, array $secrets): RequestPreview
    {
        return new RequestPreview($request->method(), self::BASE_URL . $request->path(), self::headers(LogRedactor::MASK), $request->body(), $secrets);
    }

    /**
     * @param string $bearer
     * @return array<string, string> The headers every call carries
     */
    private static function headers(string $bearer): array
    {
        return [
            'Accept' => 'application/vnd.github+json',
            'Authorization' => 'Bearer ' . $bearer,
            'X-GitHub-Api-Version' => self::API_VERSION,
        ];
    }

    /**
     * The failure an error response stands for.
     *
     * @param GitHubResponse $response A response with a 4xx or 5xx status
     * @param string $what What was asked, for the message, e.g. "Creating the release"
     * @return ConnectorError
     */
    public function failure(GitHubResponse $response, string $what): ConnectorError
    {
        $status = $response->status();
        $message = trim("{$what} failed: GitHub answered {$status}. " . $response->message());
        if ($status === 403 || $status === 429) {
            $wait = $this->rateLimitWait($response);
            if ($wait !== null) {
                return ConnectorError::rateLimited($message, $wait);
            }
        }
        if ($status < 400 || $status > 599) {
            return ConnectorError::nonRetryable($message, null, $status);
        }

        return ConnectorError::fromHttpStatus($status, $message, $response->header('retry-after'), $this->limits);
    }

    /**
     * How long a rate-limited response asks us to wait, or null when it is not a rate limit.
     *
     * @param GitHubResponse $response
     * @return string|null Seconds or an HTTP date
     */
    private function rateLimitWait(GitHubResponse $response): ?string
    {
        $retryAfter = trim((string) $response->header('retry-after'));
        if (ctype_digit($retryAfter)) {
            return (string) max(1, (int) $retryAfter);
        }
        if ($retryAfter !== '' && strtotime($retryAfter) !== false) {
            return $retryAfter;
        }
        $reset = $response->header('x-ratelimit-reset');
        if ($response->header('x-ratelimit-remaining') === '0' && $reset !== null && ctype_digit(trim($reset))) {
            return (string) max(1, (int) trim($reset) - (int) ($this->now)());
        }
        if (stripos($response->message(), 'secondary rate limit') !== false) {
            return self::SECONDARY_LIMIT_WAIT_SECONDS;
        }

        return null;
    }
}
