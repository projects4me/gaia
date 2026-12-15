<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Http;

use Gaia\Libraries\Telemetry\ClientSpanMiddleware;
use Gaia\Libraries\Telemetry\CurrentTrace;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use Phalcon\Di\Di;
use Phalcon\Di\DiInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The one way connectors call out over HTTP (PP-014, Process Platform §11), so SSRF, slow or huge answers and the
 * trace headers are handled once.
 *
 * Each call:
 * - takes http and https URLs only, and refuses a host off the allowlist (allowlist mode);
 * - resolves the host, refuses it when any of its addresses is blocked (DestinationPolicy), and pins the connection
 *   to the addresses it checked (curl's resolve option), so a DNS answer that changes between the check and the
 *   connect (DNS rebinding) cannot move the call; redirects are not followed and proxies are not used;
 * - runs within the connect and total timeouts and refuses a body over the size cap or headers over the header caps
 *   (HttpLimits; a connector may change them within the installation's ceilings). The body cap aborts the download;
 *   the header caps reject the response once its headers are in, and host resolution runs before the timeouts start;
 * - sends a child traceparent of the current trace and, when given, the caller's idempotency key.
 *
 * A response of any status is returned: what a status means is the connector's call. A blocked destination or a
 * response over the limits raises a non-retryable error; a timeout raises HttpTimeoutError (error class `timeout`)
 * and any other network failure HttpNetworkError, both retried by the runtime.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Http
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class GuardedHttpClient
{
    /**
     * The header that carries the caller's idempotency key.
     */
    public const IDEMPOTENCY_HEADER = 'Idempotency-Key';

    /**
     * The user agent sent when the caller sets none.
     */
    public const USER_AGENT = 'Projects4Me-Integrations/1.0';

    /**
     * The request options a caller may pass; the rest (TLS, redirects, proxies, sinks, timeouts) belong to the guard.
     */
    public const CALLER_OPTIONS = ['headers', 'body', 'json', 'form_params', 'multipart', 'query', 'auth'];

    /**
     * curl's error number for a timeout (CURLE_OPERATION_TIMEDOUT).
     */
    private const CURL_TIMEOUT = 28;

    /**
     * @var DestinationPolicy
     */
    private $policy;

    /**
     * @var HostResolver
     */
    private $resolver;

    /**
     * @var HttpLimits
     */
    private $limits;

    /**
     * @var callable|null
     */
    private $handler;

    /**
     * @var DiInterface|null
     */
    private $di;

    /**
     * @param DestinationPolicy $policy   which destinations may be reached
     * @param HostResolver      $resolver how host names are resolved
     * @param HttpLimits        $limits   the installation's limits
     * @param callable|null     $handler  a Guzzle handler (a test's mock), else Guzzle's default (curl)
     * @param DiInterface|null  $di       where the current trace is looked up, defaults to the default DI
     */
    public function __construct(
        DestinationPolicy $policy,
        HostResolver $resolver,
        HttpLimits $limits,
        ?callable $handler = null,
        ?DiInterface $di = null
    ) {
        $this->policy = $policy;
        $this->resolver = $resolver;
        $this->limits = $limits;
        $this->handler = $handler;
        $this->di = $di;
    }

    /**
     * A client with the installation's settings (config/integrations.php) and the system resolver.
     *
     * @param  DiInterface|null $di defaults to the default DI
     * @return GuardedHttpClient
     */
    public static function fromConfig(?DiInterface $di = null): GuardedHttpClient
    {
        $di = $di ?? Di::getDefault();
        $settings = [];
        if ($di !== null && $di->has('config')) {
            $integrations = $di->get('config')->get('integrations');
            $http = $integrations !== null ? $integrations->get('http') : null;
            $settings = $http !== null ? $http->toArray() : [];
        }

        return new self(
            DestinationPolicy::fromList((string) ($settings['allowedHosts'] ?? '')),
            new SystemHostResolver(),
            new HttpLimits($settings),
            null,
            $di
        );
    }

    /**
     * Send one request through the guard.
     *
     * @param  string      $method          e.g. GET, POST
     * @param  string      $url             an absolute http or https URL
     * @param  array       $options         Guzzle request options, only CALLER_OPTIONS
     * @param  array       $connectorLimits the connector's limits(), see HttpLimits::withConnectorLimits()
     * @param  string|null $idempotencyKey  sent as the Idempotency-Key header when given
     * @return ResponseInterface the response, whatever its status
     * @throws \InvalidArgumentException  for a request option the caller may not set
     * @throws BlockedDestinationError    for a destination the guard refuses
     * @throws ResponseLimitError         for a response over the limits
     * @throws HttpTimeoutError           when the call ran out of time
     * @throws HttpNetworkError           for any other network failure
     */
    public function send(
        string $method,
        string $url,
        array $options = [],
        array $connectorLimits = [],
        ?string $idempotencyKey = null
    ): ResponseInterface {
        $refused = array_diff(array_keys($options), self::CALLER_OPTIONS);
        if ($refused !== []) {
            throw new \InvalidArgumentException('Request options the guard owns: ' . implode(', ', $refused) . '.');
        }
        $limits = $this->limits->withConnectorLimits($connectorLimits);
        $uri = new Uri($url);
        $pin = $this->checkedPin($uri);

        $options['headers'] = $this->headers($options['headers'] ?? [], $idempotencyKey);
        $options += [
            'allow_redirects' => false,
            'http_errors' => false,
            'proxy' => '',
            'connect_timeout' => $limits->connectTimeoutSeconds(),
            'timeout' => $limits->timeoutSeconds(),
            'sink' => new CappedSink($limits->maxResponseBytes()),
            'on_headers' => function ($response) use ($limits) {
                if ($response instanceof ResponseInterface) {
                    $this->checkHeaders($response, $limits);
                }
            },
            'curl' => self::curlOptions($pin),
        ];

        try {
            $response = $this->client()->request($method, $uri, $options);
        } catch (GuzzleException $e) {
            throw $this->translated($e);
        }
        $this->checkHeaders($response, $limits);
        $size = $response->getBody()->getSize();
        if ($size !== null && $size > $limits->maxResponseBytes()) {
            throw new ResponseLimitError("The response body is larger than {$limits->maxResponseBytes()} bytes.");
        }

        return $response;
    }

    /**
     * The checked destination of a URL: [host, port, ips] where ips are the checked addresses the connection is
     * pinned to (all of them, so curl can still fall back from one to the next).
     *
     * @param  Uri $uri
     * @return array{0: string, 1: int, 2: string[]}
     * @throws BlockedDestinationError
     * @throws HttpNetworkError when the host does not resolve
     */
    private function checkedPin(Uri $uri): array
    {
        $scheme = strtolower($uri->getScheme());
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new BlockedDestinationError("Only http and https URLs may be called, not '{$scheme}'.");
        }
        $host = $uri->getHost();
        if ($host === '') {
            throw new BlockedDestinationError('The URL has no host.');
        }
        if (!$this->policy->allowsHost($host)) {
            throw new BlockedDestinationError("The host {$host} is not on the integrations allowlist.");
        }
        $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$literal];
        } elseif (self::isNumericHost($literal)) {
            throw new BlockedDestinationError("The host {$host} is a non-canonical IP address.");
        } else {
            $addresses = $this->resolver->resolve($host);
            if ($addresses === []) {
                throw new HttpNetworkError("The host {$host} did not resolve.");
            }
        }
        foreach ($addresses as $address) {
            if ($this->policy->blocksAddress($address)) {
                throw new BlockedDestinationError("The host {$host} resolves to a blocked address.");
            }
        }

        return [$host, $port, array_values(array_unique($addresses))];
    }

    /**
     * Whether a host is an IPv4 address in a non-canonical form (decimal, octal, hex or shortened, e.g. 2130706433,
     * 0x7f.1, 0177.0.0.1, 127.1). These are refused outright instead of trusting libc and curl to read them alike.
     *
     * @param  string $host
     * @return bool
     */
    private static function isNumericHost(string $host): bool
    {
        return preg_match('/^(0x[0-9a-f]*|[0-9]+)(\\.(0x[0-9a-f]*|[0-9]+))*\\.?$/i', $host) === 1;
    }

    /**
     * curl options that pin the connection to the checked address and keep it to http(s).
     *
     * @param  array $pin [host, port, ips]
     * @return array
     */
    private static function curlOptions(array $pin): array
    {
        list($host, $port, $ips) = $pin;
        $addresses = array_map(function (string $ip) {
            return strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
        }, $ips);
        $options = [CURLOPT_RESOLVE => [trim($host, '[]') . ':' . $port . ':' . implode(',', $addresses)]];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
        } elseif (defined('CURLOPT_PROTOCOLS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        return $options;
    }

    /**
     * The request headers: the caller's, a default user agent, the current trace and the idempotency key.
     *
     * @param  array       $headers
     * @param  string|null $idempotencyKey
     * @return array
     */
    private function headers(array $headers, ?string $idempotencyKey): array
    {
        $names = array_map('strtolower', array_keys($headers));
        if (!in_array('user-agent', $names, true)) {
            $headers['User-Agent'] = self::USER_AGENT;
        }
        $own = CurrentTrace::outboundHeaders($this->di);
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $own[self::IDEMPOTENCY_HEADER] = $idempotencyKey;
        }
        $headers = self::withoutHeaders($headers, array_keys($own));
        foreach ($own as $name => $value) {
            $headers[$name] = $value;
        }

        return $headers;
    }

    /**
     * The headers without the named ones, matched case-insensitively, so the guard's trace and key replace a
     * caller's instead of being sent beside them.
     *
     * @param  array    $headers
     * @param  string[] $names
     * @return array
     */
    private static function withoutHeaders(array $headers, array $names): array
    {
        $drop = array_map('strtolower', $names);

        return array_filter($headers, function ($name) use ($drop) {
            return !in_array(strtolower((string) $name), $drop, true);
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Refuse a response with more header lines or header bytes than the caps, or an announced body over the size cap.
     *
     * @param  ResponseInterface $response
     * @param  HttpLimits        $limits
     * @return void
     * @throws ResponseLimitError
     */
    private function checkHeaders(ResponseInterface $response, HttpLimits $limits): void
    {
        $lines = 0;
        $bytes = 0;
        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $lines++;
                $bytes += strlen((string) $name) + strlen((string) $value);
            }
        }
        if ($lines > $limits->maxHeaders()) {
            throw new ResponseLimitError("The response has more than {$limits->maxHeaders()} headers.");
        }
        if ($bytes > $limits->maxHeaderBytes()) {
            throw new ResponseLimitError("The response headers are larger than {$limits->maxHeaderBytes()} bytes.");
        }
        $length = $response->getHeaderLine('Content-Length');
        if (ctype_digit($length) && (int) $length > $limits->maxResponseBytes()) {
            throw new ResponseLimitError("The response body is larger than {$limits->maxResponseBytes()} bytes.");
        }
    }

    /**
     * The error a failed transfer raises: the guard's own error when one caused it, else a timeout or a network error.
     *
     * @param  \Throwable $error
     * @return \Throwable
     */
    private function translated(\Throwable $error): \Throwable
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ResponseLimitError || $cause instanceof BlockedDestinationError) {
                return $cause;
            }
        }
        if (self::isTimeout($error)) {
            return new HttpTimeoutError('The call timed out: ' . $error->getMessage(), 0, $error);
        }

        return new HttpNetworkError('The call failed on the network: ' . $error->getMessage(), 0, $error);
    }

    /**
     * Whether a failed transfer ran out of time: curl's errno when the handler reports one, else (a handler with no
     * curl context) the error message.
     *
     * @param  \Throwable $error
     * @return bool
     */
    private static function isTimeout(\Throwable $error): bool
    {
        if (method_exists($error, 'getHandlerContext')) {
            $context = $error->getHandlerContext();
            if (isset($context['errno'])) {
                return (int) $context['errno'] === self::CURL_TIMEOUT;
            }
        }

        return stripos($error->getMessage(), 'timed out') !== false;
    }

    /**
     * The Guzzle client for one call, recording a client span per call. The span is named without the URL path,
     * which may hold ids or tokens of the external system.
     *
     * @return Client
     */
    private function client(): Client
    {
        return new Client(['handler' => ClientSpanMiddleware::stack('integration', false, $this->handler, $this->di)]);
    }
}
