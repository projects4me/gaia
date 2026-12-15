<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Phalcon\Di\Di;
use Phalcon\Di\DiInterface;

/**
 * The span of one job attempt in the worker: it continues the traceparent the job was queued with (a new trace when
 * it has none) and records the lane, kind, attempt and outcome.
 *
 * While the attempt runs, its trace context is the current one, so the outbound calls and the jobs and outbox rows it
 * writes join the job's trace; the worker's own context comes back when it ends.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class JobSpan
{
    /**
     * Outcomes of an attempt that went as planned; the others (queued to retry, dead, lost) are errors.
     */
    const OK_OUTCOMES = ['succeeded', 'released'];

    /**
     * @var Tracing
     */
    private $tracing;

    /**
     * @var DiInterface|null
     */
    private $di;

    /**
     * @var SpanInterface|null the attempt's span while it runs
     */
    private $span;

    /**
     * @var TraceContext|null the context that was current before the attempt
     */
    private $previous;

    /**
     * @param Tracing $tracing
     * @param DiInterface|null $di where the current trace context is kept, defaults to the default DI
     */
    public function __construct(Tracing $tracing, ?DiInterface $di = null)
    {
        $this->tracing = $tracing;
        $this->di = $di;
    }

    /**
     * Start the attempt's span and make its context the current one.
     *
     * @param string $jobId
     * @param string $lane
     * @param string $kind
     * @param int $attempt
     * @param string|null $traceparent the traceparent the job was queued with
     * @return void
     */
    public function begin(string $jobId, string $lane, string $kind, int $attempt, ?string $traceparent): void
    {
        $this->end();
        $context = TraceContext::fromTraceparent($traceparent);
        $di = $this->di();
        if ($di !== null) {
            $this->previous = CurrentTrace::get($di);
            self::replace($di, $context);
        }
        // Tracing::startSpan never throws: it falls back to a span that records nothing.
        $this->span = $this->tracing->startSpan($context, 'job ' . $kind, SpanKind::KIND_CONSUMER, [
            'gaia.job.id' => $jobId,
            'gaia.job.lane' => $lane,
            'gaia.job.kind' => $kind,
            'gaia.job.attempt' => $attempt,
        ]);
    }

    /**
     * Record how the attempt ended.
     *
     * Only the outcome, not the error message: the job log line has it, redacted.
     *
     * @param string $outcome succeeded, queued (to retry), dead, released or lost
     * @return void
     */
    public function outcome(string $outcome): void
    {
        if ($this->span === null) {
            return;
        }
        $this->span->setAttribute('gaia.job.outcome', $outcome);
        if (in_array($outcome, self::OK_OUTCOMES, true)) {
            $this->span->setStatus(StatusCode::STATUS_OK);
        } else {
            $this->span->setStatus(StatusCode::STATUS_ERROR, $outcome);
        }
    }

    /**
     * End the attempt's span, if one runs, and give the worker its own context back.
     *
     * @return void
     */
    public function end(): void
    {
        if ($this->span === null) {
            return;
        }
        $span = $this->span;
        $this->span = null;
        try {
            // A long-running batch processor may export inside end(); a failure there must not reach the worker.
            $span->end();
        } catch (\Throwable $ignored) {
            // The span is lost; the job's own result stands.
        } finally {
            $di = $this->di();
            if ($di !== null) {
                self::replace($di, $this->previous);
            }
            $this->previous = null;
        }
    }

    /**
     * Make a context the current one (none when null). The old one is removed first: the DI keeps a shared
     * instance it already gave out even when the service is set again.
     *
     * @param DiInterface $di
     * @param TraceContext|null $context
     * @return void
     */
    private static function replace(DiInterface $di, ?TraceContext $context): void
    {
        if ($di->has(CurrentTrace::SERVICE)) {
            $di->remove(CurrentTrace::SERVICE);
        }
        if ($context !== null) {
            $di->setShared(CurrentTrace::SERVICE, $context);
        }
    }

    /**
     * @return DiInterface|null
     */
    private function di(): ?DiInterface
    {
        return $this->di ?? Di::getDefault();
    }
}
