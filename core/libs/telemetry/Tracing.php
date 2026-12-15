<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Trace\NonRecordingSpan;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Phalcon\Di\Di;
use Phalcon\Di\DiInterface;
use Phalcon\Logger\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Gaia's tracer: starts spans with the ids TraceContext already chose, and exports them.
 *
 * public/index.php and cli.php build it from config/telemetry.php and register it in the DI as `tracing`. With no
 * OTLP endpoint (or none registered, as in most unit tests) it is disabled: every span it starts is a non-recording
 * one and flush does nothing, so callers never check whether tracing is on.
 *
 * Exporting fails open: a failed or slow export is logged and the spans are dropped; it never throws.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class Tracing
{
    /**
     * The DI service name of the process's Tracing.
     */
    const SERVICE = 'tracing';

    /**
     * The instrumentation scope of Gaia's spans.
     */
    const SCOPE = 'gaia';

    /**
     * Spans kept for one export at most; more are dropped (a request or job never comes near it).
     */
    const MAX_QUEUE = 2048;

    /**
     * Spans sent in one export.
     */
    const BATCH_SIZE = 512;

    /**
     * How long a long-running process keeps spans before it exports them, in milliseconds.
     */
    const BATCH_DELAY_MS = 5000;

    /**
     * @var TracerProvider|null
     */
    private $provider;

    /**
     * @var TracerInterface|null
     */
    private $tracer;

    /**
     * @var PinnedIdGenerator
     */
    private $ids;

    /**
     * @var LoggerInterface|null
     */
    private $logger;

    /**
     * @param TracerProvider|null $provider null when tracing is off
     * @param PinnedIdGenerator $ids the provider's id generator
     * @param LoggerInterface|null $logger where a failed export is reported
     */
    private function __construct(?TracerProvider $provider, PinnedIdGenerator $ids, ?LoggerInterface $logger)
    {
        $this->provider = $provider;
        $this->tracer = $provider === null ? null : $provider->getTracer(self::SCOPE);
        $this->ids = $ids;
        $this->logger = $logger;
    }

    /**
     * The tracer of a process, exporting over OTLP/HTTP; disabled when the settings name no endpoint.
     *
     * The web keeps every span until flush() (once per request, after the response); a long-running process
     * (the worker) also exports whenever BATCH_SIZE spans or BATCH_DELAY_MS have built up.
     *
     * @param TracingSettings $settings
     * @param string $process gaia-web or gaia-cli, the service.instance role of the spans
     * @param LoggerInterface $logger
     * @param bool $longRunning whether to export during the process, not only on flush
     * @return Tracing
     */
    public static function fromSettings(
        TracingSettings $settings,
        string $process,
        LoggerInterface $logger,
        bool $longRunning = false
    ): Tracing {
        if (!$settings->enabled()) {
            return self::disabled();
        }
        try {
            $transport = (new OtlpHttpTransportFactory())->create(
                $settings->tracesUrl(),
                ContentTypes::PROTOBUF,
                [],
                null,
                $settings->exportTimeoutMs() / 1000,
                100,
                0
            );
            $processor = new BatchSpanProcessor(
                // The OTLP exporter's own log is off: FailOpenSpanExporter writes one line per failed export.
                new FailOpenSpanExporter(new SpanExporter($transport, new NullLogger()), $logger),
                Clock::getDefault(),
                self::MAX_QUEUE,
                self::BATCH_DELAY_MS,
                $settings->exportTimeoutMs(),
                self::BATCH_SIZE,
                $longRunning
            );
        } catch (\Throwable $error) {
            $logger->warning('tracing disabled: ' . $error->getMessage());
            return self::disabled();
        }

        return self::withProcessor($processor, $logger, [
            'service.name' => $settings->serviceName(),
            'deployment.environment.name' => $settings->environment(),
            'gaia.process' => $process,
        ]);
    }

    /**
     * A tracer that hands its spans to the given processor (a test's in-memory exporter, or the batch exporter).
     *
     * @param SpanProcessorInterface $processor
     * @param LoggerInterface|null $logger
     * @param array<string, string> $resource attributes of every span's resource
     * @return Tracing
     */
    public static function withProcessor(
        SpanProcessorInterface $processor,
        ?LoggerInterface $logger = null,
        array $resource = ['service.name' => 'gaia']
    ): Tracing {
        $ids = new PinnedIdGenerator();
        $provider = new TracerProvider(
            [$processor],
            new ParentBased(new AlwaysOnSampler()),
            ResourceInfo::create(Attributes::create($resource)),
            null,
            $ids
        );

        return new self($provider, $ids, $logger);
    }

    /**
     * A tracer that records nothing.
     *
     * @return Tracing
     */
    public static function disabled(): Tracing
    {
        return new self(null, new PinnedIdGenerator(), null);
    }

    /**
     * The tracer registered in the DI, or a disabled one when none is.
     *
     * @param DiInterface|null $di defaults to the default DI
     * @return Tracing
     */
    public static function current(?DiInterface $di = null): Tracing
    {
        $di = $di ?? Di::getDefault();
        if ($di !== null && $di->has(self::SERVICE)) {
            $tracing = $di->getShared(self::SERVICE);
            if ($tracing instanceof Tracing) {
                return $tracing;
            }
        }

        return self::disabled();
    }

    /**
     * Whether spans are recorded.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return $this->tracer !== null;
    }

    /**
     * Start the span of a trace context: its trace id and span id, under its parent span (none for a new trace).
     *
     * @param TraceContext $context
     * @param string $name
     * @param int $kind a SpanKind constant
     * @param array<string, mixed> $attributes
     * @param float|null $startTime microtime(true) when the work started, defaults to now
     * @return SpanInterface
     */
    public function startSpan(
        TraceContext $context,
        string $name,
        int $kind,
        array $attributes = [],
        ?float $startTime = null
    ): SpanInterface {
        return $this->start(
            $context->traceId(),
            $context->spanId(),
            $context->parentSpanId(),
            $context->flags(),
            $name,
            $kind,
            $attributes,
            $startTime
        );
    }

    /**
     * Start a span with the given ids.
     *
     * @param string $traceId
     * @param string $spanId
     * @param string|null $parentSpanId null for the root of a new trace
     * @param string $flags the W3C trace flags, e.g. 01 (sampled)
     * @param string $name
     * @param int $kind a SpanKind constant
     * @param array<string, mixed> $attributes
     * @param float|null $startTime microtime(true) when the work started, defaults to now
     * @return SpanInterface
     */
    public function start(
        string $traceId,
        string $spanId,
        ?string $parentSpanId,
        string $flags,
        string $name,
        int $kind,
        array $attributes = [],
        ?float $startTime = null
    ): SpanInterface {
        if ($this->tracer === null) {
            return self::nonRecording($traceId, $spanId, $flags);
        }
        // Tracing fails open here too: a span that cannot start must not fail the request or job it describes.
        try {
            $builder = $this->tracer->spanBuilder($name)->setSpanKind($kind)
                ->setAttributes(self::present($attributes));
            $builder->setParent($parentSpanId === null ? Context::getRoot() : Span::wrap(
                SpanContext::createFromRemoteParent($traceId, $parentSpanId, (int) hexdec($flags))
            )->storeInContext(Context::getRoot()));
            if ($startTime !== null) {
                $builder->setStartTimestamp((int) round($startTime * 1e9));
            }
            $this->ids->pin($traceId, $spanId);
            try {
                return $builder->startSpan();
            } finally {
                $this->ids->clear();
            }
        } catch (\Throwable $error) {
            $this->warn('trace span not started: ' . get_class($error));
            return self::nonRecording($traceId, $spanId, $flags);
        }
    }

    /**
     * A span that records nothing, with the given ids.
     *
     * @param string $traceId
     * @param string $spanId
     * @param string $flags
     * @return SpanInterface
     */
    private static function nonRecording(string $traceId, string $spanId, string $flags): SpanInterface
    {
        return new NonRecordingSpan(SpanContext::create($traceId, $spanId, (int) hexdec($flags)));
    }

    /**
     * Export the spans that ended; a failure is logged, never thrown.
     *
     * @return void
     */
    public function flush(): void
    {
        if ($this->provider === null) {
            return;
        }
        try {
            $this->provider->forceFlush();
        } catch (\Throwable $error) {
            $this->warn('trace export failed: ' . $error->getMessage());
        }
    }

    /**
     * Export what is left and stop: the end of a long-running process.
     *
     * @return void
     */
    public function shutdown(): void
    {
        if ($this->provider === null) {
            return;
        }
        try {
            $this->provider->shutdown();
        } catch (\Throwable $error) {
            $this->warn('trace export failed: ' . $error->getMessage());
        }
        $this->provider = null;
        $this->tracer = null;
    }

    /**
     * The attributes without empty values, which a span does not need.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private static function present(array $attributes): array
    {
        return array_filter($attributes, function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /**
     * @param string $message
     * @return void
     */
    private function warn(string $message): void
    {
        if ($this->logger === null) {
            return;
        }
        try {
            $this->logger->warning($message);
        } catch (\Throwable $ignored) {
            // A broken log must not fail the request either.
        }
    }
}
