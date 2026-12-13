<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

/**
 * The W3C trace context of one piece of work: a request or a CLI command.
 *
 * It continues the trace of an incoming `traceparent` header (version 00, or the
 * first four fields of a higher version) or
 * starts a new one with a random 16-byte trace id. Gaia's own span gets a new
 * random 8-byte span id either way; the incoming span becomes its parent.
 * The trace id is the correlation id people see on responses and in logs.
 *
 * Immutable; an invalid or missing header is ignored and a new trace starts.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 * @see     https://www.w3.org/TR/trace-context/#traceparent-header
 */
final class TraceContext
{
    /**
     * The only traceparent version Gaia reads and writes.
     */
    const VERSION = '00';

    /**
     * Flags for a trace Gaia starts: sampled, so downstream services record it.
     */
    const SAMPLED = '01';

    /**
     * version-traceid-parentid-flags, lowercase hex only.
     */
    const PATTERN = '/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})(-.*)?$/';

    /**
     * @var string 32 lowercase hex characters
     */
    private $traceId;

    /**
     * @var string 16 lowercase hex characters, this service's span
     */
    private $spanId;

    /**
     * @var string|null 16 lowercase hex characters, the caller's span; null for a new trace
     */
    private $parentSpanId;

    /**
     * @var string 2 lowercase hex characters
     */
    private $flags;

    /**
     * @param string      $traceId      32 lowercase hex characters
     * @param string      $spanId       16 lowercase hex characters
     * @param string|null $parentSpanId 16 lowercase hex characters, or null
     * @param string      $flags        2 lowercase hex characters
     */
    private function __construct(string $traceId, string $spanId, ?string $parentSpanId, string $flags)
    {
        $this->traceId = $traceId;
        $this->spanId = $spanId;
        $this->parentSpanId = $parentSpanId;
        $this->flags = $flags;
    }

    /**
     * Continue the trace of a traceparent header, or start a new trace when
     * the header is missing or invalid.
     *
     * @param string|null $traceparent the incoming header value
     * @return self
     */
    public static function fromTraceparent(?string $traceparent): self
    {
        $parsed = self::parse($traceparent);
        if ($parsed === null) {
            return self::start();
        }
        return new self($parsed[0], self::newSpanId(), $parsed[1], $parsed[2]);
    }

    /**
     * Start a new trace.
     *
     * @return self
     */
    public static function start(): self
    {
        return new self(self::randomHex(16), self::newSpanId(), null, self::SAMPLED);
    }

    /**
     * Whether Gaia can read a traceparent header value.
     *
     * @param string|null $traceparent
     * @return bool
     */
    public static function isValid(?string $traceparent): bool
    {
        return self::parse($traceparent) !== null;
    }

    /**
     * The correlation id: the 32-hex trace id.
     *
     * @return string
     */
    public function correlationId(): string
    {
        return $this->traceId;
    }

    /**
     * @return string 32 lowercase hex characters
     */
    public function traceId(): string
    {
        return $this->traceId;
    }

    /**
     * @return string 16 lowercase hex characters, this service's span
     */
    public function spanId(): string
    {
        return $this->spanId;
    }

    /**
     * @return string|null the caller's span id; null when this trace started here
     */
    public function parentSpanId(): ?string
    {
        return $this->parentSpanId;
    }

    /**
     * @return string 2 lowercase hex characters
     */
    public function flags(): string
    {
        return $this->flags;
    }

    /**
     * The traceparent of this service's span.
     *
     * @return string
     */
    public function traceparent(): string
    {
        return self::render($this->traceId, $this->spanId, $this->flags);
    }

    /**
     * A traceparent for an outbound call: the same trace and flags, with a
     * new span id for the call.
     *
     * @return string
     */
    public function childTraceparent(): string
    {
        return self::render($this->traceId, self::newSpanId(), $this->flags);
    }

    /**
     * @param string|null $traceparent
     * @return array|null [traceId, parentSpanId, flags], or null when invalid
     */
    private static function parse(?string $traceparent): ?array
    {
        if ($traceparent === null || !preg_match(self::PATTERN, trim($traceparent), $matches)) {
            return null;
        }
        // Version ff is invalid; version 00 has exactly four fields; a higher version may append
        // more fields, and its first four are read as version 00 (W3C trace context, 3.2.4).
        $version = $matches[1];
        $rest = isset($matches[5]) ? $matches[5] : '';
        if ($version === 'ff' || ($version === '00' && $rest !== '')) {
            return null;
        }
        // All-zero ids are invalid (W3C trace context, sections 3.2.2.3 and 3.2.2.4).
        if (self::isZero($matches[2]) || self::isZero($matches[3])) {
            return null;
        }
        return [$matches[2], $matches[3], $matches[4]];
    }

    /**
     * @param string $traceId
     * @param string $spanId
     * @param string $flags
     * @return string
     */
    private static function render(string $traceId, string $spanId, string $flags): string
    {
        return self::VERSION . '-' . $traceId . '-' . $spanId . '-' . $flags;
    }

    /**
     * @return string a random, non-zero 8-byte span id
     */
    private static function newSpanId(): string
    {
        return self::randomHex(8);
    }

    /**
     * @param int $bytes
     * @return string random, non-zero lowercase hex of the given byte length
     */
    private static function randomHex(int $bytes): string
    {
        do {
            $hex = bin2hex(random_bytes($bytes));
        } while (self::isZero($hex));
        return $hex;
    }

    /**
     * @param string $hex
     * @return bool
     */
    private static function isZero(string $hex): bool
    {
        return trim($hex, '0') === '';
    }
}
