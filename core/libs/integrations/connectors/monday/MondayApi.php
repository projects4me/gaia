<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\Monday;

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
 * The monday.com GraphQL API (https://api.monday.com/v2) transport: sends one query or mutation through the guarded
 * client with the connection's API token in the Authorization header, reads the answer and classes failures
 * (Integrations D-001, D-023, Runtime D-003).
 *
 * monday.com answers most failures with status 200 and an `errors` list, each with an `extensions.code`. Classing:
 * the complexity budget or rate limit codes (COMPLEXITY_BUDGET_EXHAUSTED, ComplexityException, RATE_LIMIT_EXCEEDED,
 * DAILY_LIMIT_EXCEEDED) and a 429 are rate limited, waiting for `retry_in_seconds` or Retry-After (60 seconds when
 * there is none); an unauthorized code, a 401 or a 403 need attention; every other GraphQL error (a missing board, a
 * bad column value) is not retryable; for a failed status without errors it is ConnectorError::fromHttpStatus.
 * Network failures and timeouts are retryable; a blocked destination or an oversized answer is not.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\Monday
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class MondayApi
{
    public const URL = 'https://api.monday.com/v2';
    public const API_VERSION = '2025-01';
    public const DEFAULT_RATE_LIMIT_WAIT_SECONDS = '60';

    private const RATE_LIMITED_CODES = ['COMPLEXITY_BUDGET_EXHAUSTED', 'ComplexityException', 'RATE_LIMIT_EXCEEDED', 'DAILY_LIMIT_EXCEEDED', 'Rate Limit Exceeded'];
    private const UNAUTHORIZED_CODES = ['UserUnauthorizedException', 'Unauthorized', 'USER_UNAUTHORIZED'];

    private GuardedHttpClient $http;
    private ConnectorLimits $limits;

    public function __construct(GuardedHttpClient $http, ConnectorLimits $limits)
    {
        $this->http = $http;
        $this->limits = $limits;
    }

    /**
     * Send one query and return its response, whatever its status or errors.
     *
     * @throws ConnectorError When the connection has no token, the call could not be made or its answer cannot be read
     */
    public function sendRequest(MondayRequest $request, ConnectorConnection $connection): MondayResponse
    {
        $options = ['headers' => $this->headers($this->token($connection)), 'json' => $request->body()];
        try {
            $response = $this->http->send('POST', self::URL, $options, [
                'connectTimeoutSeconds' => $this->limits->connectTimeoutSeconds(),
                'timeoutSeconds' => $this->limits->totalTimeoutSeconds(),
            ]);
        } catch (HttpTimeoutError | HttpNetworkError $e) {
            throw ConnectorError::retryable('monday.com could not be reached: ' . $this->scrub($e->getMessage(), $connection), null);
        } catch (BlockedDestinationError | ResponseLimitError $e) {
            throw ConnectorError::nonRetryable('The monday.com call was refused: ' . $this->scrub($e->getMessage(), $connection), null);
        }

        $raw = (string) $response->getBody();
        $status = $response->getStatusCode();
        $body = [];
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $body = $decoded;
            } elseif ($status < 300) {
                throw ConnectorError::nonRetryable('monday.com answered with a body that is not JSON.', null, $status);
            }
        }
        $retryAfter = $response->hasHeader('retry-after') ? $response->getHeaderLine('retry-after') : null;

        return new MondayResponse($status, $body, $retryAfter);
    }

    /**
     * What sendRequest would send, with the token masked; sends nothing.
     */
    public function preview(MondayRequest $request, ConnectorConnection $connection): RequestPreview
    {
        return new RequestPreview('POST', self::URL, $this->headers(LogRedactor::MASK), $request->body(), $connection->secretValues());
    }

    /**
     * The failure a response with errors (or a failed status) stands for.
     *
     * @param MondayResponse $response A response that is not a success
     * @param string $what What was asked, for the message, e.g. "Creating the item"
     * @param string[] $hide Further values to keep out of the message (a webhook's callback URL)
     */
    public function failure(MondayResponse $response, string $what, array $hide = []): ConnectorError
    {
        $status = $response->status();
        $message = trim("{$what} failed: monday.com answered {$status}. " . $response->message());
        foreach ($hide as $value) {
            if ($value !== '') {
                $message = str_replace($value, LogRedactor::MASK, $message);
            }
        }
        $codes = array_column($response->errors(), 'code');
        if ($status === 429 || array_intersect($codes, self::RATE_LIMITED_CODES) !== []) {
            return ConnectorError::rateLimited($message, $this->wait($response));
        }
        if ($status === 401 || $status === 403 || array_intersect($codes, self::UNAUTHORIZED_CODES) !== []) {
            return ConnectorError::needsAttention($message, null, $status);
        }
        if ($status === 408 || ($status >= 500 && $status <= 599) || ($status >= 400 && $status <= 599 && $response->errors() === [])) {
            return ConnectorError::fromHttpStatus($status, $message, $response->retryAfter(), $this->limits);
        }

        return ConnectorError::nonRetryable($message, null, $status);
    }

    /**
     * Seconds to wait: monday.com's own `retry_in_seconds`, else Retry-After, else a minute.
     */
    private function wait(MondayResponse $response): string
    {
        foreach ($response->errors() as $error) {
            if ($error['retryIn'] !== null) {
                return $error['retryIn'];
            }
        }
        $wait = trim((string) $response->retryAfter());

        return $wait !== '' ? $wait : self::DEFAULT_RATE_LIMIT_WAIT_SECONDS;
    }

    private function headers(string $token): array
    {
        return [
            'Accept' => 'application/json',
            'Authorization' => $token,
            'API-Version' => self::API_VERSION,
        ];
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
        $token = trim((string) $connection->secret(MondayConnector::FIELD_TOKEN));
        if ($token === '') {
            throw ConnectorError::needsAttention('The monday.com connection needs an API token.');
        }

        return $token;
    }
}
