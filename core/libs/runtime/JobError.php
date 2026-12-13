<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * A job handler's failure with a known error class (Runtime D-003; Process Platform — Durable runtime 3.3, 4.4). The
 * class decides what JobFailurePolicy does with the job; any other Throwable counts as retryable.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
abstract class JobError extends \RuntimeException
{
    public const RETRYABLE = 'retryable';
    public const RATE_LIMITED = 'rate_limited';
    public const NON_RETRYABLE = 'non_retryable';
    public const NEEDS_ATTENTION = 'needs_attention';

    /**
     * The error class as recorded on the job's attempt.
     *
     * @return string One of the class constants
     */
    abstract public function errorClass(): string;

    /**
     * The error for a third party's HTTP error response: 429 is rate limited (retryable when it has no Retry-After),
     * 401 and 403 need attention, 408, 425 and 5xx are retryable, and any other 4xx (400, 404, 422, ...) is not
     * retryable.
     *
     * @param int $status The response's status code, 400 or above
     * @param string $message
     * @param string|null $retryAfter The response's Retry-After header
     * @return JobError
     * @throws \InvalidArgumentException When the status is not an error status
     */
    public static function fromHttpStatus(int $status, string $message, ?string $retryAfter = null): JobError
    {
        if ($status < 400 || $status > 599) {
            throw new \InvalidArgumentException("HTTP status {$status} is not an error.");
        }
        if ($status === 429) {
            return $retryAfter === null || trim($retryAfter) === ''
                ? new RetryableJobError($message, $status)
                : new RateLimitedJobError($message, $retryAfter, $status);
        }
        if ($status === 401 || $status === 403) {
            return new NeedsAttentionJobError($message, $status);
        }
        if ($status >= 500 || $status === 408 || $status === 425) {
            return new RetryableJobError($message, $status);
        }

        return new NonRetryableJobError($message, $status);
    }
}
