<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Telemetry\TraceContext;

/**
 * A job a worker has claimed, as a handler sees it: the leased `jobs` row with its payload decoded.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Job
{
    /**
     * @var array
     */
    private $row;

    /**
     * @param array $row The job's row, as JobQueue::claim returns it
     */
    public function __construct(array $row)
    {
        $this->row = $row;
    }

    /**
     * @return string
     */
    public function id(): string
    {
        return (string) $this->row['id'];
    }

    /**
     * @return string
     */
    public function lane(): string
    {
        return (string) $this->row['lane'];
    }

    /**
     * @return string
     */
    public function kind(): string
    {
        return (string) $this->row['kind'];
    }

    /**
     * The attempt this run is, from 1.
     *
     * @return int
     */
    public function attempt(): int
    {
        return (int) ($this->row['attempts'] ?? 0);
    }

    /**
     * Whether the job may be attempted again after this attempt: its attempts are not used up. The retry window may
     * still end the job sooner (JobFailurePolicy).
     *
     * @return bool
     */
    public function attemptsLeft(): bool
    {
        return $this->attempt() < (int) ($this->row['maxAttempts'] ?? 0);
    }

    /**
     * Whether an earlier try of this job failed: a counted attempt before this one, or a failure that was not counted
     * (a rate limit leaves the attempt number as it was but keeps its error).
     *
     * @return bool
     */
    public function failedBefore(): bool
    {
        return $this->attempt() > 1 || (string) ($this->row['lastError'] ?? '') !== '';
    }

    /**
     * The payload, decoded from JSON; an empty array when the job has none.
     *
     * @return array
     */
    public function payload(): array
    {
        $payload = json_decode((string) ($this->row['payload'] ?? ''), true);

        return is_array($payload) ? $payload : [];
    }

    /**
     * @return string|null The job's concurrency key
     */
    public function concurrencyKey(): ?string
    {
        return self::key($this->row['concurrencyKey'] ?? null);
    }

    /**
     * @return string|null The job's second concurrency key (Runtime D-013)
     */
    public function groupKey(): ?string
    {
        return self::key($this->row['groupKey'] ?? null);
    }

    /**
     * @return string|null
     */
    public function runId(): ?string
    {
        return $this->row['runId'] ?? null;
    }

    /**
     * @return string|null
     */
    public function stepId(): ?string
    {
        return $this->row['stepId'] ?? null;
    }

    /**
     * @return string|null The W3C traceparent the job was queued with
     */
    public function traceparent(): ?string
    {
        $traceparent = $this->row['traceparent'] ?? null;

        return $traceparent === '' ? null : $traceparent;
    }

    /**
     * @return string|null The trace id from the job's traceparent; null when it has none or it is not valid
     */
    public function traceId(): ?string
    {
        $traceparent = $this->traceparent();
        if (!TraceContext::isValid($traceparent)) {
            return null;
        }

        return TraceContext::fromTraceparent($traceparent)->traceId();
    }

    /**
     * @return array The job's row, as stored
     */
    public function row(): array
    {
        return $this->row;
    }

    /**
     * @param mixed $key
     * @return string|null The key, or null when the column is empty
     */
    private static function key($key): ?string
    {
        return $key === null || $key === '' ? null : (string) $key;
    }
}
