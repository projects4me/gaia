<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * Decides a job's next state after a failed attempt, from the error's class (Runtime D-003; Process Platform —
 * Durable runtime 3.3, 4.4):
 *
 * - retryable (and any Throwable that is not a JobError): queued again after an exponential backoff with full jitter,
 *   until the job has used its maxAttempts or the retry would fall past the window from its first attempt; then dead;
 * - rate limited: queued again when Retry-After says, but never sooner than the backoff base (so a 429 with
 *   `Retry-After: 0` cannot spin the job), not counted as an attempt; dead only when that falls past the window (a
 *   Retry-After that cannot be read is treated as retryable);
 * - not retryable, or needing attention: dead at once.
 *
 * The numbers come from RuntimeConfig::retry() for the job's kind.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobFailurePolicy
{
    /**
     * The longest error message kept, in bytes.
     */
    public const MAX_ERROR_BYTES = 8192;

    /**
     * @var RuntimeConfig
     */
    private $config;

    /**
     * @var callable
     */
    private $random;

    /**
     * @param RuntimeConfig $config
     * @param callable|null $random fn(int $max): int, a whole number from 0 to $max; random_int by default
     */
    public function __construct(RuntimeConfig $config, ?callable $random = null)
    {
        $this->config = $config;
        $this->random = $random ?? function (int $max): int {
            return random_int(0, $max);
        };
    }

    /**
     * @param string $kind The job's kind
     * @param int $attempt The attempt that failed, from 1
     * @param int $maxAttempts The job's maxAttempts
     * @param \DateTimeImmutable $firstAttemptAt When the job's first attempt started
     * @param \DateTimeImmutable $now
     * @param \Throwable $error What the handler threw
     * @param array $retry The job's own backoffs (baseSeconds, maxBackoffSeconds), from its payload's `retry` entry
     * @return JobFailure
     */
    public function decide(
        string $kind,
        int $attempt,
        int $maxAttempts,
        \DateTimeImmutable $firstAttemptAt,
        \DateTimeImmutable $now,
        \Throwable $error,
        array $retry = []
    ): JobFailure {
        $settings = new RetrySettings($retry, $this->config->retry($kind));
        $class = $error instanceof JobError ? $error->errorClass() : JobError::RETRYABLE;
        $message = self::message($error);
        $windowEnd = $firstAttemptAt->modify('+' . $settings->windowSeconds() . ' seconds');

        if ($class === JobError::NON_RETRYABLE || $class === JobError::NEEDS_ATTENTION) {
            return new JobFailure(JobFailure::DEAD, null, true, $class, $message);
        }
        if ($error instanceof RateLimitedJobError) {
            $retryAt = $error->retryAt($now);
            if ($retryAt !== null) {
                $retryAt = max($retryAt, $now->modify('+' . $settings->baseSeconds() . ' seconds'));
                return $retryAt > $windowEnd
                    ? new JobFailure(JobFailure::DEAD, null, false, $class, $message)
                    : new JobFailure(JobFailure::QUEUED, $retryAt, false, $class, $message);
            }
            $class = JobError::RETRYABLE;
        }

        if ($attempt >= $maxAttempts) {
            return new JobFailure(JobFailure::DEAD, null, true, $class, $message);
        }
        $dueAt = $now->modify('+' . $this->backoffMilliseconds($settings, $attempt) . ' milliseconds');

        return $dueAt > $windowEnd
            ? new JobFailure(JobFailure::DEAD, null, true, $class, $message)
            : new JobFailure(JobFailure::QUEUED, $dueAt, true, $class, $message);
    }

    /**
     * The wait before the next attempt, drawn evenly between 0 and the backoff ceiling (full jitter).
     *
     * @param RetrySettings $settings
     * @param int $attempt
     * @return int
     */
    private function backoffMilliseconds(RetrySettings $settings, int $attempt): int
    {
        $ceiling = (int) round($settings->backoffCeilingSeconds($attempt) * 1000);

        return max(0, min($ceiling, (int) call_user_func($this->random, $ceiling)));
    }

    /**
     * The error's message as the attempt and the job keep it: a JobError's own message, any other Throwable's class
     * and message, with invalid UTF-8 replaced and NUL bytes removed, cut to MAX_ERROR_BYTES without splitting a UTF-8
     * character.
     *
     * @param \Throwable $error
     * @return string
     */
    private static function message(\Throwable $error): string
    {
        $message = $error instanceof JobError ? $error->getMessage() : get_class($error) . ': ' . $error->getMessage();
        if ($message === '') {
            $message = get_class($error);
        }

        // Invalid bytes and NUL (a binary response body) would be refused by a Postgres text column.
        $message = str_replace("\0", '', mb_scrub($message, 'UTF-8'));

        return mb_strcut($message, 0, self::MAX_ERROR_BYTES, 'UTF-8');
    }
}
