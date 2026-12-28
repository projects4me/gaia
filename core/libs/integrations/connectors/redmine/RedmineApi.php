<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Redmine;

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
 * The Redmine REST API (JSON) transport: sends one call to the connection's base URL through the guarded client with
 * the connection's API key in the X-Redmine-API-Key header, reads the answer and classes failures (Integrations
 * D-001, D-024, Runtime D-003).
 *
 * Classing, beyond ConnectorError::fromHttpStatus: a 401 or 403 needs attention; a 422 (validation) is not
 * retryable and carries Redmine's messages; a 429 (from a proxy in front) waits for Retry-After (60 seconds when
 * absent); network failures and timeouts are retryable; a blocked destination (the guarded client's SSRF policy) or
 * an oversized answer is not.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Redmine
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RedmineApi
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
     * Send one call and return its response, whatever its status.
     *
     * @param string $path Starting with /, its variable segments already encoded
     * @param array $query The call's own query parameters
     * @param array|null $json The request body
     * @throws ConnectorError When the connection has no valid base URL or key, the call could not be made or its answer cannot be read
     */
    public function send(string $method, string $path, ConnectorConnection $connection, array $query = [], ?array $json = null): RedmineResponse
    {
        $site = RedmineSite::from($connection->config(RedmineConnector::FIELD_BASE_URL));
        $options = ['headers' => ['Accept' => 'application/json', 'X-Redmine-API-Key' => $this->key($connection)]];
        if ($json !== null) {
            $options['json'] = $json;
        }
        try {
            $response = $this->http->send($method, self::url($site, $path, $query), $options, [
                'connectTimeoutSeconds' => $this->limits->connectTimeoutSeconds(),
                'timeoutSeconds' => $this->limits->totalTimeoutSeconds(),
            ]);
        } catch (HttpTimeoutError | HttpNetworkError $e) {
            throw ConnectorError::retryable('Redmine could not be reached: ' . $this->scrub($e->getMessage(), $connection), null);
        } catch (BlockedDestinationError | ResponseLimitError $e) {
            throw ConnectorError::nonRetryable('The Redmine call was refused: ' . $this->scrub($e->getMessage(), $connection), null);
        }

        $raw = (string) $response->getBody();
        $status = $response->getStatusCode();
        $body = [];
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $body = $decoded;
            } elseif ($status < 300) {
                throw ConnectorError::nonRetryable("Redmine answered {$method} {$path} with a body that is not JSON.", null, $status);
            }
        }
        $retryAfter = $response->hasHeader('retry-after') ? $response->getHeaderLine('retry-after') : null;

        return new RedmineResponse($status, $body, $retryAfter);
    }

    /**
     * Send the call an operation built.
     *
     * @throws ConnectorError
     */
    public function sendRequest(RedmineRequest $request, ConnectorConnection $connection): RedmineResponse
    {
        return $this->send($request->method(), $request->path(), $connection, $request->query(), $request->body());
    }

    /**
     * What sendRequest would send, with the API key masked; sends nothing.
     *
     * @throws ConnectorError When the connection has no valid base URL
     */
    public function preview(RedmineRequest $request, ConnectorConnection $connection): RequestPreview
    {
        $site = RedmineSite::from($connection->config(RedmineConnector::FIELD_BASE_URL));
        $headers = ['Accept' => 'application/json', 'X-Redmine-API-Key' => LogRedactor::MASK];

        return new RequestPreview($request->method(), self::url($site, $request->path(), $request->query()), $headers, $request->body(), $connection->secretValues());
    }

    /**
     * The failure an error response stands for.
     *
     * @param RedmineResponse $response A response with a 4xx or 5xx status
     * @param string $what What was asked, for the message, e.g. "Creating the issue"
     */
    public function failure(RedmineResponse $response, string $what): ConnectorError
    {
        $status = $response->status();
        $message = trim("{$what} failed: Redmine answered {$status}. " . $response->message());
        if ($status < 400 || $status > 599) {
            return ConnectorError::nonRetryable($message, null, $status);
        }
        if ($status === 429) {
            $wait = trim((string) $response->retryAfter());

            return ConnectorError::rateLimited($message, $wait !== '' ? $wait : self::DEFAULT_RATE_LIMIT_WAIT_SECONDS);
        }
        if ($status === 401) {
            return ConnectorError::needsAttention($message, null, $status);
        }

        return ConnectorError::fromHttpStatus($status, $message, $response->retryAfter(), $this->limits);
    }

    private static function url(RedmineSite $site, string $path, array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
        }

        return $site->baseUrl() . $path . ($pairs === [] ? '' : '?' . implode('&', $pairs));
    }

    private function scrub(string $text, ConnectorConnection $connection): string
    {
        $secrets = array_filter($connection->secretValues(), function ($value) {
            return is_string($value) && $value !== '';
        });
        usort($secrets, function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });
        $text = str_replace(array_merge($secrets, array_map('rawurlencode', $secrets)), LogRedactor::MASK, $text);
        $masked = preg_replace(array_keys(LogRedactor::TEXT_PATTERNS), array_values(LogRedactor::TEXT_PATTERNS), $text);

        return $masked ?? LogRedactor::MASK;
    }

    /**
     * @throws ConnectorError Needs attention when the connection has no API key
     */
    private function key(ConnectorConnection $connection): string
    {
        $key = $connection->secret(RedmineConnector::FIELD_API_KEY);
        $key = $key === null ? '' : trim($key);
        if ($key === '') {
            throw ConnectorError::needsAttention('The Redmine connection needs an API key.');
        }

        return $key;
    }
}
