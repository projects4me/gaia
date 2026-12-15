<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events\Support;

use Gaia\Libraries\Events\EventRegistry;
use Gaia\Libraries\Telemetry\ClientSpanMiddleware;
use Gaia\Libraries\Telemetry\CurrentTrace;

/**
 * This class posts a domain-event envelope to Hermes. Failures are logged
 * and swallowed so the REST save is not rolled back.
 *
 * @class   HermesPublisher
 * @package Gaia\MVC\REST\Controllers\Components\Events\Support
 */
class HermesPublisher
{
    /**
     * Optional injectable HTTP client. Callables receive the envelope.
     *
     * @var  mixed
     * @type mixed
     */
    protected $httpClient;

    /**
     * The event registry that decides which events go to Hermes.
     *
     * @var  EventRegistry
     * @type EventRegistry
     */
    protected $registry;

    /**
     * Whether the last envelope reached Hermes.
     *
     * @var  bool
     * @type bool
     */
    protected $delivered = false;

    /**
     * Creates a publisher, optionally with a test HTTP client and registry.
     *
     * @param  mixed              $httpClient Guzzle client or callable that receives the envelope.
     * @param  EventRegistry|null $registry   The event registry; null reads app/metadata/events.php.
     * @method __construct
     * @return void
     */
    public function __construct($httpClient = null, ?EventRegistry $registry = null)
    {
        $this->httpClient = $httpClient;
        $this->registry = $registry ?: new EventRegistry();
    }

    /**
     * Builds and posts a domain-event envelope. Returns null when required
     * fields are missing or the registry does not send the event to Hermes
     * (unknown, disabled or not on the hermes channel).
     *
     * @param  string $eventName    Event name from EventNames.
     * @param  string $projectId    Project id, or user:<userId> for notifications.
     * @param  string $resourceType Resource type (issue, milestone, comment, ...).
     * @param  string $resourceId   Persisted resource id.
     * @param  array  $changes      Field values the client can apply.
     * @param  array  $meta         Extra envelope metadata.
     * @method publishDomainEvent
     * @return array|null The posted envelope, or null when nothing was sent.
     */
    public function publishDomainEvent(
        $eventName,
        $projectId,
        $resourceType,
        $resourceId,
        array $changes = array(),
        array $meta = array()
    ) {
        global $logger;

        if (empty($eventName) || empty($projectId) || empty($resourceType) || empty($resourceId)) {
            return null;
        }
        if (!$this->registry->has($eventName)) {
            if ($logger) {
                $logger->error('Hermes publish rejected unknown event: ' . $eventName);
            }
            return null;
        }
        if (!$this->registry->publishes($eventName, EventRegistry::CHANNEL_HERMES)) {
            if ($logger) {
                $logger->debug('Hermes publish skipped, the registry does not send it to Hermes: ' . $eventName);
            }
            return null;
        }

        $envelope = LiveEventEnvelope::build(
            $eventName,
            $projectId,
            $resourceType,
            $resourceId,
            $changes,
            $meta
        );
        $this->delivered = $this->postEnvelope($envelope);
        return $envelope;
    }

    /**
     * Whether the last envelope publishDomainEvent built reached Hermes. The
     * publish fails open, so callers that must count lost events ask here.
     *
     * @method wasDelivered
     * @return bool
     */
    public function wasDelivered()
    {
        return $this->delivered;
    }

    /**
     * POSTs the envelope to Hermes /publish, with a child traceparent so the
     * publish joins the current trace. Catch and log any throwable.
     *
     * @param  array $envelope The envelope built by LiveEventEnvelope.
     * @method postEnvelope
     * @return bool Whether the POST went through.
     */
    protected function postEnvelope(array $envelope)
    {
        global $logger;

        try {
            if (is_callable($this->httpClient)) {
                ($this->httpClient)($envelope);
                return true;
            }

            $client = $this->httpClient ?: new \GuzzleHttp\Client(array(
                'timeout' => 2.0,
                'connect_timeout' => 0.5,
                // A client span per publish, under the current request's or job's span.
                'handler' => ClientSpanMiddleware::stack('hermes', true),
            ));
            $client->post($this->publishUrl(), array(
                'headers' => array(
                    'Content-Type' => 'application/json',
                    'X-Hermes-Secret' => $this->secret(),
                ) + CurrentTrace::outboundHeaders(),
                'json' => $envelope,
            ));
            return true;
        } catch (\Throwable $e) {
            if ($logger) {
                $logger->error('Hermes ingest failed: ' . $e->getMessage() . $this->responseDetail($e));
            }
            return false;
        }
    }

    /**
     * Returns the Hermes response body of a failed publish, for the log line.
     *
     * @param  \Throwable $e The failure.
     * @method responseDetail
     * @return string
     */
    protected function responseDetail(\Throwable $e)
    {
        try {
            if (!method_exists($e, 'getResponse') || !$e->getResponse()) {
                return '';
            }

            $body = $e->getResponse()->getBody()->read(500);
        } catch (\Throwable $readError) {
            return '';
        }

        return $body === '' ? '' : ' | response: ' . $body;
    }

    /**
     * Returns the Hermes ingest URL from config, env, or the Docker default.
     *
     * @method publishUrl
     * @return string
     */
    protected function publishUrl()
    {
        return rtrim($this->setting('url', getenv('HERMES_URL') ?: 'http://host.docker.internal:9000'), '/') . '/publish';
    }

    /**
     * Returns the shared ingest secret sent as X-Hermes-Secret.
     *
     * @method secret
     * @return string
     */
    protected function secret()
    {
        return $this->setting('secret', getenv('HERMES_SECRET') ?: 'hermes-dev-secret');
    }

    /**
     * Reads a hermes.* setting, falling back to the given default.
     *
     * @param  string $key      Setting key (url or secret).
     * @param  string $fallback Value used when the setting is empty.
     * @method setting
     * @return string
     */
    protected function setting($key, $fallback)
    {
        global $settings;

        if ($settings && isset($settings->hermes) && isset($settings->hermes->$key) && $settings->hermes->$key) {
            return (string) $settings->hermes->$key;
        }

        return $fallback;
    }
}
