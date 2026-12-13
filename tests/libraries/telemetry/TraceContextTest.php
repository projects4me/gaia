<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Telemetry;

use Gaia\Libraries\Telemetry\TraceContext;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for TraceContext: parsing a W3C traceparent, starting a new trace
 * and rendering the child traceparent of an outbound call.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TraceContextTest extends TestCase
{
    const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
    const SPAN_ID = '00f067aa0ba902b7';
    const VALID = '00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01';

    const TRACEPARENT = '/^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$/';

    public function testAValidHeaderContinuesItsTrace(): void
    {
        $context = TraceContext::fromTraceparent(self::VALID);

        $this->assertSame(self::TRACE_ID, $context->traceId());
        $this->assertSame(self::TRACE_ID, $context->correlationId());
        $this->assertSame(self::SPAN_ID, $context->parentSpanId());
        $this->assertSame('01', $context->flags());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $context->spanId());
        $this->assertNotSame(self::SPAN_ID, $context->spanId());
    }

    public function testSurroundingWhitespaceIsIgnored(): void
    {
        $this->assertSame(self::TRACE_ID, TraceContext::fromTraceparent('  ' . self::VALID . ' ')->correlationId());
    }

    public function testTheFlagsAreKept(): void
    {
        $context = TraceContext::fromTraceparent('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-00');

        $this->assertSame('00', $context->flags());
        $this->assertStringEndsWith('-00', $context->childTraceparent());
    }

    /**
     * @dataProvider invalidHeaders
     */
    public function testAnInvalidOrMissingHeaderStartsANewTrace(?string $header): void
    {
        $this->assertFalse(TraceContext::isValid($header));

        $context = TraceContext::fromTraceparent($header);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $context->correlationId());
        $this->assertNotSame(self::TRACE_ID, $context->correlationId());
        $this->assertNull($context->parentSpanId());
        $this->assertSame(TraceContext::SAMPLED, $context->flags());
    }

    public static function invalidHeaders(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'garbage' => ['not-a-traceparent'],
            'version ff' => ['ff-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01'],
            'uppercase hex' => ['00-' . strtoupper(self::TRACE_ID) . '-' . self::SPAN_ID . '-01'],
            'short trace id' => ['00-' . substr(self::TRACE_ID, 1) . '-' . self::SPAN_ID . '-01'],
            'short span id' => ['00-' . self::TRACE_ID . '-' . substr(self::SPAN_ID, 1) . '-01'],
            'zero trace id' => ['00-' . str_repeat('0', 32) . '-' . self::SPAN_ID . '-01'],
            'zero span id' => ['00-' . self::TRACE_ID . '-' . str_repeat('0', 16) . '-01'],
            'trailing field' => [self::VALID . '-extra'],
            'non-hex' => ['00-' . str_repeat('g', 32) . '-' . self::SPAN_ID . '-01'],
        ];
    }

    public function testValidHeadersAreValid(): void
    {
        $this->assertTrue(TraceContext::isValid(self::VALID));
    }

    public function testAHigherVersionIsReadAsVersion00(): void
    {
        $context = TraceContext::fromTraceparent('cc-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01-future-field');

        $this->assertSame(self::TRACE_ID, $context->correlationId());
        $this->assertSame(self::SPAN_ID, $context->parentSpanId());
        $this->assertMatchesRegularExpression(self::TRACEPARENT, $context->childTraceparent());
        $this->assertTrue(TraceContext::isValid('01-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01'));
    }

    public function testStartMakesANewRandomTrace(): void
    {
        $first = TraceContext::start();
        $second = TraceContext::start();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first->traceId());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $first->spanId());
        $this->assertNotSame($first->traceId(), $second->traceId());
        $this->assertNull($first->parentSpanId());
        $this->assertMatchesRegularExpression(self::TRACEPARENT, $first->traceparent());
        $this->assertTrue(TraceContext::isValid($first->traceparent()));
    }

    public function testTheChildKeepsTheTraceWithANewSpan(): void
    {
        $context = TraceContext::fromTraceparent(self::VALID);

        $child = $context->childTraceparent();
        $other = $context->childTraceparent();

        $this->assertTrue(TraceContext::isValid($child));
        $this->assertSame(self::TRACE_ID, TraceContext::fromTraceparent($child)->traceId());
        $this->assertSame(explode('-', $child)[0] . '-' . self::TRACE_ID, substr($child, 0, 35));
        $this->assertNotSame(self::SPAN_ID, explode('-', $child)[2]);
        $this->assertNotSame($child, $other);
    }

    public function testTraceparentRendersThisSpan(): void
    {
        $context = TraceContext::fromTraceparent(self::VALID);

        $this->assertSame('00-' . self::TRACE_ID . '-' . $context->spanId() . '-01', $context->traceparent());
    }
}
