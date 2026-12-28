<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Jira;

use Gaia\Libraries\Integrations\ConnectorConnection;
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
 * The Jira Cloud REST API (v3) transport: sends one call to the connection's site through the guarded client with
 * the account's Basic credentials (email and API token), reads the JSON answer and classes failures (Integrations
 * D-001, Runtime D-003).
 *
 * Classing, beyond ConnectorError::fromHttpStatus: a 429 waits for its Retry-After (a minute when Jira sends none);
 * a 401 or 403 needs attention (the credentials or their permissions); network failures and timeouts are retryable;
 * a blocked destination or an oversized answer is not.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Jira
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JiraApi
{
    public const DEFAULT_RATE_LIMIT_WAIT_SECONDS = '60';

    private GuardedHttpClient $http;
    private ConnectorLimits $limits;

    public function __construct(GuardedHttpClient $http, ConnectorLimits $limits)
    {
        $this->http = $http;
        $this->limits = $limits;
    }

    /**
     * Send one call to the connection's site and return its response, whatever its status.
     *
     * @param string $method
     * @param string $path Starting with /, its variable segments already encoded
     * @param ConnectorConnection $connection
     * @param array|null $json The request body
     * @return JiraResponse
     * @throws ConnectorError When the connection has no valid site or credentials, the call could not be made or its
     *                        answer cannot be read
     */
    public function send(string $method, string $path, ConnectorConnection $connection, ?array $json = null): JiraResponse
    {
        $site = JiraSite::from($connection->config(JiraConnector::FIELD_SITE_URL));
        $options = ['headers' => self::headers(self::basicCredentials($connection))];
        if ($json !== null) {
            $options['json'] = $json;
        }
        try {
            $response = $this->http->send($method, $site->baseUrl() . $path, $options, [
                'connectTimeoutSeconds' => $this->limits->connectTimeoutSeconds(),
                'timeoutSeconds' => $this->limits->totalTimeoutSeconds(),
            ]);
        } catch (HttpTimeoutError | HttpNetworkError $e) {
            throw ConnectorError::retryable("Jira could not be reached: {$e->getMessage()}", $e);
        } catch (BlockedDestinationError | ResponseLimitError $e) {
            throw ConnectorError::nonRetryable("The Jira call was refused: {$e->getMessage()}", $e);
        }

        $raw = (string) $response->getBody();
        $body = [];
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) && $response->getStatusCode() < 300) {
                throw ConnectorError::nonRetryable("Jira answered {$method} {$path} with a body that is not JSON.", null, $response->getStatusCode());
            }
            // An error page (an HTML 502 from the edge) is classed by its status, not refused as unreadable.
            $body = is_array($decoded) ? $decoded : [];
        }
        $headers = [];
        if ($response->hasHeader('retry-after')) {
            $headers['retry-after'] = $response->getHeaderLine('retry-after');
        }

        return new JiraResponse($response->getStatusCode(), $body, $headers);
    }

    /**
     * Send the call an operation built.
     *
     * @param JiraRequest $request
     * @param ConnectorConnection $connection
     * @return JiraResponse
     * @throws ConnectorError
     */
    public function sendRequest(JiraRequest $request, ConnectorConnection $connection): JiraResponse
    {
        return $this->send($request->method(), $request->path(), $connection, $request->body());
    }

    /**
     * What sendRequest would send, with the credentials masked and the connection's secrets masked; sends nothing.
     *
     * @param JiraRequest $request
     * @param ConnectorConnection $connection
     * @return RequestPreview
     * @throws ConnectorError When the connection has no valid site
     */
    public function preview(JiraRequest $request, ConnectorConnection $connection): RequestPreview
    {
        $site = JiraSite::from($connection->config(JiraConnector::FIELD_SITE_URL));

        return new RequestPreview($request->method(), $site->baseUrl() . $request->path(), self::headers(LogRedactor::MASK), $request->body(), $connection->secretValues());
    }

    /**
     * The failure an error response stands for.
     *
     * @param JiraResponse $response A response with a 4xx or 5xx status
     * @param string $what What was asked, for the message, e.g. "Creating the issue"
     * @return ConnectorError
     */
    public function failure(JiraResponse $response, string $what): ConnectorError
    {
        $status = $response->status();
        $message = trim("{$what} failed: Jira answered {$status}. " . $response->message());
        if ($status < 400 || $status > 599) {
            return ConnectorError::nonRetryable($message, null, $status);
        }
        if ($status === 429) {
            $wait = trim((string) $response->header('retry-after'));

            return ConnectorError::rateLimited($message, $wait !== '' ? $wait : self::DEFAULT_RATE_LIMIT_WAIT_SECONDS);
        }
        if ($status === 401 || $status === 403) {
            return ConnectorError::needsAttention($message, null, $status);
        }

        return ConnectorError::fromHttpStatus($status, $message, $response->header('retry-after'), $this->limits);
    }

    /**
     * @param string $credentials email:token, or the mask
     * @return array<string, string>
     */
    private static function headers(string $credentials): array
    {
        return [
            'Accept' => 'application/json',
            'Authorization' => 'Basic ' . ($credentials === LogRedactor::MASK ? $credentials : base64_encode($credentials)),
        ];
    }

    /**
     * @throws ConnectorError Needs attention when the connection has no email or API token
     */
    private static function basicCredentials(ConnectorConnection $connection): string
    {
        $email = $connection->secret(JiraConnector::FIELD_EMAIL);
        $token = $connection->secret(JiraConnector::FIELD_API_TOKEN);
        if ($email === null || $email === '' || $token === null || $token === '') {
            throw ConnectorError::needsAttention('The Jira connection needs the account email and an API token.');
        }

        return "{$email}:{$token}";
    }
}
