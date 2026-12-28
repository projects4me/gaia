<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Trello;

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
 * The Trello REST API (https://api.trello.com/1) transport: sends one call through the guarded client with the
 * connection's API key and token, which Trello takes as the `key` and `token` query parameters, reads the answer and
 * classes failures (Integrations D-001, D-021, Runtime D-003).
 *
 * The credentials are in the URL, so nothing that holds the URL may show it: a preview masks them, and the message of
 * a transport failure (whose text can hold the URL) is scrubbed of every secret of the connection before it is thrown.
 *
 * Classing, beyond ConnectorError::fromHttpStatus: a 429 waits for its Retry-After (10 seconds, one of Trello's rate
 * windows, when Trello sends none); a 401 or 403 needs attention (the key and token, or their access to the
 * object); network failures and timeouts are retryable; a blocked destination or an oversized answer is not.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Trello
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TrelloApi
{
    public const BASE_URL = 'https://api.trello.com/1';
    public const DEFAULT_RATE_LIMIT_WAIT_SECONDS = '10';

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
     * @return TrelloResponse
     * @throws ConnectorError When the connection has no key or token, the call could not be made or its answer cannot be read
     */
    public function send(string $method, string $path, ConnectorConnection $connection, array $query = [], ?array $json = null): TrelloResponse
    {
        $url = self::url($path, $query, $this->key($connection), $this->token($connection));
        $options = ['headers' => ['Accept' => 'application/json']];
        if ($json !== null) {
            $options['json'] = $json;
        }
        try {
            $response = $this->http->send($method, $url, $options, [
                'connectTimeoutSeconds' => $this->limits->connectTimeoutSeconds(),
                'timeoutSeconds' => $this->limits->totalTimeoutSeconds(),
            ]);
        } catch (HttpTimeoutError | HttpNetworkError $e) {
            throw ConnectorError::retryable('Trello could not be reached: ' . $this->scrub($e->getMessage(), $connection), null);
        } catch (BlockedDestinationError | ResponseLimitError $e) {
            throw ConnectorError::nonRetryable('The Trello call was refused: ' . $this->scrub($e->getMessage(), $connection), null);
        }

        $raw = (string) $response->getBody();
        $status = $response->getStatusCode();
        $body = [];
        $text = '';
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $body = $decoded;
            } elseif ($status < 300) {
                throw ConnectorError::nonRetryable("Trello answered {$method} {$path} with a body that is not JSON.", null, $status);
            } else {
                // Trello's errors are mostly short plain text; an HTML error page from the edge is classed by status.
                $text = $raw;
            }
        }
        $retryAfter = $response->hasHeader('retry-after') ? $response->getHeaderLine('retry-after') : null;

        return new TrelloResponse($status, $body, $text, $retryAfter);
    }

    /**
     * Send the call an operation built.
     *
     * @throws ConnectorError
     */
    public function sendRequest(TrelloRequest $request, ConnectorConnection $connection): TrelloResponse
    {
        return $this->send($request->method(), $request->path(), $connection, $request->query(), $request->body());
    }

    /**
     * What sendRequest would send, with the key and token masked and the connection's secrets masked; sends nothing.
     */
    public function preview(TrelloRequest $request, ConnectorConnection $connection): RequestPreview
    {
        $url = self::url($request->path(), $request->query(), LogRedactor::MASK, LogRedactor::MASK);

        return new RequestPreview($request->method(), $url, ['Accept' => 'application/json'], $request->body(), $connection->secretValues());
    }

    /**
     * The failure an error response stands for.
     *
     * @param TrelloResponse $response A response with a 4xx or 5xx status
     * @param string $what What was asked, for the message, e.g. "Creating the card"
     * @param string[] $hide Further values to keep out of the message (a webhook's callback URL)
     */
    public function failure(TrelloResponse $response, string $what, array $hide = []): ConnectorError
    {
        $status = $response->status();
        $message = trim("{$what} failed: Trello answered {$status}. " . $response->message());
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

    /**
     * @param string $key The API key, or the mask
     * @param string $token The token, or the mask
     */
    private static function url(string $path, array $query, string $key, string $token): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
        }
        $pairs[] = 'key=' . ($key === LogRedactor::MASK ? $key : rawurlencode($key));
        $pairs[] = 'token=' . ($token === LogRedactor::MASK ? $token : rawurlencode($token));

        return self::BASE_URL . $path . '?' . implode('&', $pairs);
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
        $key = $connection->secret(TrelloConnector::FIELD_API_KEY);
        if ($key === null || $key === '') {
            throw ConnectorError::needsAttention('The Trello connection needs an API key and a token.');
        }

        return $key;
    }

    /**
     * @throws ConnectorError Needs attention when the connection has no token
     */
    private function token(ConnectorConnection $connection): string
    {
        $token = $connection->secret(TrelloConnector::FIELD_TOKEN);
        if ($token === null || $token === '') {
            throw ConnectorError::needsAttention('The Trello connection needs an API key and a token.');
        }

        return $token;
    }
}
