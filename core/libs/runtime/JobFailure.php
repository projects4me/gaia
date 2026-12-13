<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * What happens to a job after a failed attempt, as JobFailurePolicy decided it (Runtime D-003): queued again at
 * dueAt or dead, whether the attempt counts towards maxAttempts, and the attempt's error class and message.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobFailure
{
    public const QUEUED = 'queued';
    public const DEAD = 'dead';

    /**
     * The attempt outcomes a failure records: failed, or rate limited (not counted).
     */
    public const OUTCOME_FAILED = 'failed';
    public const OUTCOME_RATE_LIMITED = 'rate_limited';

    /**
     * @var string
     */
    private $status;

    /**
     * @var \DateTimeImmutable|null
     */
    private $dueAt;

    /**
     * @var bool
     */
    private $counted;

    /**
     * @var string
     */
    private $errorClass;

    /**
     * @var string
     */
    private $error;

    /**
     * @param string $status QUEUED or DEAD
     * @param \DateTimeImmutable|null $dueAt When the job runs again; null when it is dead
     * @param bool $counted Whether the attempt counts towards maxAttempts
     * @param string $errorClass One of the JobError class constants
     * @param string $error The message, already cut to size
     */
    public function __construct(
        string $status,
        ?\DateTimeImmutable $dueAt,
        bool $counted,
        string $errorClass,
        string $error
    ) {
        $this->status = $status;
        $this->dueAt = $dueAt;
        $this->counted = $counted;
        $this->errorClass = $errorClass;
        $this->error = $error;
    }

    /**
     * @return string QUEUED or DEAD
     */
    public function status(): string
    {
        return $this->status;
    }

    /**
     * @return bool
     */
    public function isDead(): bool
    {
        return $this->status === self::DEAD;
    }

    /**
     * @return \DateTimeImmutable|null When the job runs again; null when it is dead
     */
    public function dueAt(): ?\DateTimeImmutable
    {
        return $this->dueAt;
    }

    /**
     * @return bool Whether the attempt counts towards maxAttempts (a rate-limited one does not)
     */
    public function counted(): bool
    {
        return $this->counted;
    }

    /**
     * @return string The attempt's outcome: failed, or rate limited when the attempt does not count
     */
    public function outcome(): string
    {
        return $this->counted ? self::OUTCOME_FAILED : self::OUTCOME_RATE_LIMITED;
    }

    /**
     * @return string One of the JobError class constants
     */
    public function errorClass(): string
    {
        return $this->errorClass;
    }

    /**
     * @return string The error message for the attempt and the job's lastError
     */
    public function error(): string
    {
        return $this->error;
    }
}
