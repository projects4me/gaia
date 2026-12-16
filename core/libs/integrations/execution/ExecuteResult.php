<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Integrations\OperationResult;

/**
 * The final result of an integration.execute job, which resumes the waiting step (Integrations D-006): the
 * operation's output, a business outcome it declares (with its output), or a failure after the last attempt (with the
 * error class and message, already masked).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ExecuteResult
{
    public const SUCCEEDED = 'succeeded';
    public const BUSINESS_OUTCOME = 'business_outcome';
    public const FAILED = 'failed';

    /**
     * The failure class of a call that ran out of time; the runtime retries it as retryable, but the step reads it
     * apart (Workflows D-008, `error:timeout`).
     */
    public const TIMEOUT = 'timeout';

    private string $kind;
    private array $output;
    private ?string $businessOutcome;
    private ?string $errorClass;
    private ?string $error;
    private ?int $durationMs = null;

    private function __construct(string $kind, array $output, ?string $businessOutcome, ?string $errorClass, ?string $error)
    {
        $this->kind = $kind;
        $this->output = $output;
        $this->businessOutcome = $businessOutcome;
        $this->errorClass = $errorClass;
        $this->error = $error;
    }

    /**
     * The result of a call that returned: its output or its business outcome.
     *
     * @param OperationResult $result
     * @return ExecuteResult
     */
    public static function of(OperationResult $result): ExecuteResult
    {
        return $result->isBusinessOutcome()
            ? new self(self::BUSINESS_OUTCOME, $result->output(), $result->businessOutcome(), null, null)
            : new self(self::SUCCEEDED, $result->output(), null, null, null);
    }

    /**
     * The job is dead: its last attempt failed, or its error is never retried.
     *
     * @param string $errorClass One of the JobError class constants, or TIMEOUT
     * @param string $error The masked message
     * @return ExecuteResult
     */
    public static function failed(string $errorClass, string $error): ExecuteResult
    {
        return new self(self::FAILED, [], null, $errorClass, $error);
    }

    /**
     * @return string One of the class constants
     */
    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * @return bool
     */
    public function isFailure(): bool
    {
        return $this->kind === self::FAILED;
    }

    /**
     * @return array
     */
    public function output(): array
    {
        return $this->output;
    }

    /**
     * @return string|null
     */
    public function businessOutcome(): ?string
    {
        return $this->businessOutcome;
    }

    /**
     * @return string|null
     */
    public function errorClass(): ?string
    {
        return $this->errorClass;
    }

    /**
     * @return string|null
     */
    public function error(): ?string
    {
        return $this->error;
    }

    /**
     * The result with the time its call took (Workflows D-013).
     *
     * @param int $durationMs
     * @return ExecuteResult
     */
    public function withDurationMs(int $durationMs): ExecuteResult
    {
        $copy = clone $this;
        $copy->durationMs = max(0, $durationMs);

        return $copy;
    }

    /**
     * @return int|null How long the call took; null when it is not known (a job that died with no call to time).
     */
    public function durationMs(): ?int
    {
        return $this->durationMs;
    }
}
