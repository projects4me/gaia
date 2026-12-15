<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

use Gaia\Libraries\Runtime\JobError;
use Gaia\Libraries\Runtime\NeedsAttentionJobError;
use Gaia\Libraries\Runtime\NonRetryableJobError;
use Gaia\Libraries\Runtime\RateLimitedJobError;
use Gaia\Libraries\Runtime\RetryableJobError;

/**
 * A connector's failure, classed by the runtime's error classes (Integrations D-001, Runtime D-003): retryable
 * (timeouts, resets, 5xx), rate limited (429 with Retry-After), non-retryable (bad input, 404, 422, unreadable
 * responses) or needs attention (401, 403: credentials or grants a person has to fix). toJobError() gives the job
 * error the worker hands to JobQueue::fail. A declared business outcome is never a ConnectorError: it is an
 * OperationResult. withResponse() adds what the remote system answered, for the delivery record (Integrations D-006).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConnectorError extends \RuntimeException
{
    private string $errorClass;
    private ?string $retryAfter;
    private ?int $httpStatus;
    private ?RemoteResponse $response = null;

    private function __construct(string $errorClass, string $message, ?int $httpStatus, ?string $retryAfter, ?\Throwable $previous)
    {
        parent::__construct($message, $httpStatus ?? 0, $previous);
        $this->errorClass = $errorClass;
        $this->httpStatus = $httpStatus;
        $this->retryAfter = $retryAfter;
    }

    /**
     * A failure that may pass on its own: a timeout, a reset connection, a 5xx.
     */
    public static function retryable(string $message, ?\Throwable $previous = null, ?int $httpStatus = null): ConnectorError
    {
        return new self(JobError::RETRYABLE, $message, $httpStatus, null, $previous);
    }

    /**
     * The external system asked us to wait until Retry-After (seconds or an HTTP date). A blank Retry-After gives
     * no time to wait for, so the failure is retryable on the runtime's own backoff, as fromHttpStatus() classes it.
     */
    public static function rateLimited(string $message, string $retryAfter, ?\Throwable $previous = null): ConnectorError
    {
        if (trim($retryAfter) === '') {
            return self::retryable($message, $previous, 429);
        }

        return new self(JobError::RATE_LIMITED, $message, 429, trim($retryAfter), $previous);
    }

    /**
     * A failure a repeat cannot fix: bad input, a missing remote record, a response the connector cannot read.
     */
    public static function nonRetryable(string $message, ?\Throwable $previous = null, ?int $httpStatus = null): ConnectorError
    {
        return new self(JobError::NON_RETRYABLE, $message, $httpStatus, null, $previous);
    }

    /**
     * A failure a person has to fix: revoked or expired credentials, missing grants.
     */
    public static function needsAttention(string $message, ?\Throwable $previous = null, ?int $httpStatus = null): ConnectorError
    {
        return new self(JobError::NEEDS_ATTENTION, $message, $httpStatus, null, $previous);
    }

    /**
     * The error for an external system's HTTP error response. The runtime's mapping applies (JobError::fromHttpStatus:
     * 429 rate limited, or retryable without Retry-After; 401 and 403 need attention; 408, 425 and 5xx retryable; other
     * 4xx not retryable), except that a status the connector lists in its limits' retryable statuses is retryable.
     *
     * @param int $status The response's status, 400 to 599
     * @param string $message
     * @param string|null $retryAfter The response's Retry-After header
     * @param ConnectorLimits|null $limits The connector's limits
     * @return ConnectorError
     * @throws \InvalidArgumentException When the status is not an error status
     */
    public static function fromHttpStatus(int $status, string $message, ?string $retryAfter = null, ?ConnectorLimits $limits = null): ConnectorError
    {
        $class = JobError::fromHttpStatus($status, $message, $retryAfter)->errorClass();
        if ($class === JobError::NON_RETRYABLE && $limits !== null && in_array($status, $limits->retryableStatuses(), true)) {
            $class = JobError::RETRYABLE;
        }

        return new self($class, $message, $status, $class === JobError::RATE_LIMITED ? trim((string) $retryAfter) : null, null);
    }

    /**
     * @return string A JobError class constant
     */
    public function errorClass(): string
    {
        return $this->errorClass;
    }

    /**
     * @return string|null The Retry-After header when rate limited
     */
    public function retryAfter(): ?string
    {
        return $this->retryAfter;
    }

    /**
     * @return int|null The external system's HTTP status, when the failure was a response
     */
    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }

    /**
     * The runtime's job error of the same class, wrapping this one, for the worker to fail the job with.
     *
     * @return JobError
     */
    public function toJobError(): JobError
    {
        $code = $this->httpStatus ?? 0;
        switch ($this->errorClass) {
            case JobError::RATE_LIMITED:
                return new RateLimitedJobError($this->getMessage(), (string) $this->retryAfter, $code, $this);
            case JobError::NON_RETRYABLE:
                return new NonRetryableJobError($this->getMessage(), $code, $this);
            case JobError::NEEDS_ATTENTION:
                return new NeedsAttentionJobError($this->getMessage(), $code, $this);
            default:
                return new RetryableJobError($this->getMessage(), $code, $this);
        }
    }

    /**
     * The same failure with another message (a masked one): its class, HTTP status, Retry-After, response and cause
     * are kept.
     *
     * @param string $message
     * @return ConnectorError A new error
     */
    public function withMessage(string $message): ConnectorError
    {
        $copy = new self($this->errorClass, $message, $this->httpStatus, $this->retryAfter, $this->getPrevious());
        $copy->response = $this->response;

        return $copy;
    }

    /**
     * Add what the remote system answered. An exception cannot be cloned, so this sets it on the error itself.
     *
     * @param RemoteResponse $response
     * @return ConnectorError This error
     */
    public function withResponse(RemoteResponse $response): ConnectorError
    {
        $this->response = $response;

        return $this;
    }

    /**
     * What the remote system answered: the response the connector added, or one with the error's HTTP status.
     *
     * @return RemoteResponse|null Null when the connector told neither
     */
    public function response(): ?RemoteResponse
    {
        if ($this->response === null && $this->httpStatus !== null) {
            return new RemoteResponse($this->httpStatus);
        }

        return $this->response;
    }
}
