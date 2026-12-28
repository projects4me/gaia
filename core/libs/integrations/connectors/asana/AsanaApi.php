<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Asana;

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
 * The Asana REST API (https://app.asana.com/api/1.0) transport: sends one call through the guarded client with the
 * connection's personal access token as a Bearer header, reads the answer and classes failures (Integrations D-001,
 * D-022, Runtime D-003).
 *
 * Classing, beyond ConnectorError::fromHttpStatus: a 429 waits for its Retry-After (60 seconds, Asana's rate window,
 * when Asana sends none); a 401 or 403 needs attention; network failures and timeouts are retryable; a blocked
 * destination or an oversized answer is not.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Asana
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AsanaApi
{
    public const BASE_URL = 'https://app.asana.com/api/1.0';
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
     * @param string $method
     * @param string $path Starting with /, its variable segments already encoded
     * @param ConnectorConnection $connection
     * @param array $query The call's own query parameters
     * @param array|null $json The request body
     * @return AsanaResponse
     * @throws ConnectorError When the connection has no token, the call could not be made or its answer cannot be read
     */
    public function send(string $method, string $path, ConnectorConnection $connection, array $query = [], ?array $json = null): AsanaResponse
    {
        $options = ['headers' => ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $this->token($connection)]];
        if ($json !== null) {
            $options['json'] = $json;
        }
        try {
            $response = $this->http->send($method, self::url($path, $query), $options, [
                'connectTimeoutSeconds' => $this->limits->connectTimeoutSeconds(),
                'timeoutSeconds' => $this->limits->totalTimeoutSeconds(),
            ]);
        } catch (HttpTimeoutError | HttpNetworkError $e) {
            throw ConnectorError::retryable('Asana could not be reached: ' . $this->scrub($e->getMessage(), $connection), null);
        } catch (BlockedDestinationError | ResponseLimitError $e) {
            throw ConnectorError::nonRetryable('The Asana call was refused: ' . $this->scrub($e->getMessage(), $connection), null);
        }

        $raw = (string) $response->getBody();
        $status = $response->getStatusCode();
        $body = [];
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $body = $decoded;
            } elseif ($status < 300) {
                throw ConnectorError::nonRetryable("Asana answered {$method} {$path} with a body that is not JSON.", null, $status);
            }
        }
        $retryAfter = $response->hasHeader('retry-after') ? $response->getHeaderLine('retry-after') : null;

        return new AsanaResponse($status, $body, $retryAfter);
    }

    /**
     * Send the call an operation built.
     *
     * @throws ConnectorError
     */
    public function sendRequest(AsanaRequest $request, ConnectorConnection $connection): AsanaResponse
    {
        return $this->send($request->method(), $request->path(), $connection, $request->query(), $request->body());
    }

    /**
     * What sendRequest would send, with the token masked; sends nothing.
     */
    public function preview(AsanaRequest $request, ConnectorConnection $connection): RequestPreview
    {
        $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . LogRedactor::MASK];

        return new RequestPreview($request->method(), self::url($request->path(), $request->query()), $headers, $request->body(), $connection->secretValues());
    }

    /**
     * The failure an error response stands for.
     *
     * @param AsanaResponse $response A response with a 4xx or 5xx status
     * @param string $what What was asked, for the message, e.g. "Creating the task"
     * @param string[] $hide Further values to keep out of the message (a webhook's callback URL)
     */
    public function failure(AsanaResponse $response, string $what, array $hide = []): ConnectorError
    {
        $status = $response->status();
        $message = trim("{$what} failed: Asana answered {$status}. " . $response->message());
        foreach ($hide as $value) {
            if ($value !== '') {
                $message = str_replace($value, LogRedactor::MASK, $message);
            }
        }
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

    private static function url(string $path, array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
        }

        return self::BASE_URL . $path . ($pairs === [] ? '' : '?' . implode('&', $pairs));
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
     * @throws ConnectorError Needs attention when the connection has no token
     */
    private function token(ConnectorConnection $connection): string
    {
        $token = $connection->secret(AsanaConnector::FIELD_TOKEN);
        if ($token === null || $token === '') {
            throw ConnectorError::needsAttention('The Asana connection needs a personal access token.');
        }

        return $token;
    }
}
