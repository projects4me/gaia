<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Telemetry;

use Gaia\Libraries\Telemetry\CurrentTrace;
use Gaia\Libraries\Telemetry\JobSpan;
use Gaia\Libraries\Telemetry\TraceContext;
use Gaia\Libraries\Telemetry\Tracing;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use Phalcon\Di\Di;
use PHPUnit\Framework\TestCase;

/**
 * A job attempt's span continues the job's stored traceparent, records lane, kind, attempt and outcome, and makes the
 * job's trace the current one while it runs.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobSpanTest extends TestCase
{
    const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    const REQUEST_SPAN = '00f067aa0ba902b7';

    /**
     * @var InMemoryExporter
     */
    private $exporter;

    /**
     * @var Di
     */
    private $di;

    /**
     * @var TraceContext
     */
    private $workerContext;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter();
        $this->workerContext = TraceContext::start();
        $this->di = new Di();
        $this->di->setShared(CurrentTrace::SERVICE, $this->workerContext);
    }

    private function jobSpan(): JobSpan
    {
        return new JobSpan(Tracing::withProcessor(new SimpleSpanProcessor($this->exporter)), $this->di);
    }

    public function testTheAttemptContinuesTheJobsTraceAndIsCurrentWhileItRuns(): void
    {
        $jobSpan = $this->jobSpan();
        $this->assertSame($this->workerContext, CurrentTrace::get($this->di), 'resolved before the job');

        $jobSpan->begin('job-1', 'workflow', 'workflow.step', 2, '00-' . self::TRACE_ID . '-' . self::REQUEST_SPAN . '-01');
        $during = CurrentTrace::get($this->di);
        $jobSpan->outcome('succeeded');
        $jobSpan->end();

        $span = $this->exporter->getSpans()[0];
        $this->assertSame('job workflow.step', $span->getName());
        $this->assertSame(SpanKind::KIND_CONSUMER, $span->getKind());
        $this->assertSame(self::TRACE_ID, $span->getTraceId());
        $this->assertSame(self::REQUEST_SPAN, $span->getParentSpanId());
        $this->assertSame('workflow', $span->getAttributes()->get('gaia.job.lane'));
        $this->assertSame('workflow.step', $span->getAttributes()->get('gaia.job.kind'));
        $this->assertSame(2, $span->getAttributes()->get('gaia.job.attempt'));
        $this->assertSame('job-1', $span->getAttributes()->get('gaia.job.id'));
        $this->assertSame('succeeded', $span->getAttributes()->get('gaia.job.outcome'));
        $this->assertSame(StatusCode::STATUS_OK, $span->getStatus()->getCode());

        $this->assertSame(self::TRACE_ID, $during->traceId());
        $this->assertSame($span->getSpanId(), $during->spanId(), 'outbound calls hang under the job span');
        $this->assertSame($this->workerContext, CurrentTrace::get($this->di), 'the worker context is back');
    }

    public function testAFailedAttemptIsAnErrorWithItsOutcomeOnly(): void
    {
        $jobSpan = $this->jobSpan();
        $jobSpan->begin('job-2', 'external', 'integration.execute', 1, null);
        $jobSpan->outcome('queued');
        $jobSpan->end();

        $span = $this->exporter->getSpans()[0];
        $this->assertSame('0000000000000000', $span->getParentSpanId(), 'a job queued without a trace starts one');
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $this->assertSame('queued', $span->getStatus()->getDescription());
    }

    public function testEndWithoutABeginDoesNothingAndBeginEndsAnOpenAttempt(): void
    {
        $jobSpan = $this->jobSpan();
        $jobSpan->end();
        $jobSpan->begin('job-3', 'default', 'a', 1, null);
        $jobSpan->begin('job-4', 'default', 'b', 1, null);
        $jobSpan->end();

        $this->assertSame(['job a', 'job b'], array_map(function ($span) {
            return $span->getName();
        }, $this->exporter->getSpans()));
        $this->assertSame($this->workerContext, CurrentTrace::get($this->di));
    }

    public function testAnExportThatThrowsAtTheEndStillGivesTheWorkerItsContextBack(): void
    {
        $jobSpan = new JobSpan(Tracing::withProcessor(self::throwingProcessor(false, true)), $this->di);
        $jobSpan->begin('job-5', 'default', 'a', 1, null);
        $jobSpan->outcome('succeeded');
        $jobSpan->end();

        $this->assertSame($this->workerContext, CurrentTrace::get($this->di), 'the worker context is back');
        $jobSpan->end();
        $this->assertSame($this->workerContext, CurrentTrace::get($this->di), 'a second end does nothing');
    }

    public function testASpanThatCannotStartLeavesTheAttemptRunningWithItsContext(): void
    {
        $jobSpan = new JobSpan(Tracing::withProcessor(self::throwingProcessor(true, false)), $this->di);
        $jobSpan->begin('job-6', 'default', 'a', 1, '00-' . self::TRACE_ID . '-' . self::REQUEST_SPAN . '-01');

        $this->assertSame(self::TRACE_ID, CurrentTrace::get($this->di)->traceId(), 'the job trace is current');
        $jobSpan->end();
        $this->assertSame($this->workerContext, CurrentTrace::get($this->di));
    }

    /**
     * A span processor that throws when a span starts or ends.
     *
     * @param bool $onStart
     * @param bool $onEnd
     * @return SpanProcessorInterface
     */
    private static function throwingProcessor(bool $onStart, bool $onEnd): SpanProcessorInterface
    {
        return new class ($onStart, $onEnd) implements SpanProcessorInterface {
            private $onStart;
            private $onEnd;

            public function __construct(bool $onStart, bool $onEnd)
            {
                $this->onStart = $onStart;
                $this->onEnd = $onEnd;
            }

            public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
            {
                if ($this->onStart) {
                    throw new \RuntimeException('start failed');
                }
            }

            public function onEnd(ReadableSpanInterface $span): void
            {
                if ($this->onEnd) {
                    throw new \RuntimeException('export failed');
                }
            }

            public function forceFlush(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }

            public function shutdown(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }
        };
    }
}
