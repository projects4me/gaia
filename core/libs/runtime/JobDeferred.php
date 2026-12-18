<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * Thrown by a handler whose job cannot run yet because what it calls is held (Integrations D-009): an open circuit or
 * a paused connection. It is not a job failure: the worker rolls the handler's writes back, holds the job's
 * concurrency key until the given time and gives the job back to the queue without counting the attempt, so the job
 * and every other job of the key wait queued until the hold runs out or is released.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobDeferred extends \RuntimeException
{
    private string $key;
    private \DateTimeImmutable $until;
    private string $reason;

    /**
     * @param string             $key    The concurrency key to hold, e.g. connection:<id>
     * @param \DateTimeImmutable $until  When the hold runs out
     * @param string             $reason Why, e.g. circuit_open (JobQueue::holdKey)
     */
    public function __construct(string $key, \DateTimeImmutable $until, string $reason)
    {
        parent::__construct("Deferred until {$until->format('Y-m-d H:i:s')} UTC: {$key} is held ({$reason}).");
        $this->key = $key;
        $this->until = $until;
        $this->reason = $reason;
    }

    /**
     * @return string
     */
    public function key(): string
    {
        return $this->key;
    }

    /**
     * @return \DateTimeImmutable
     */
    public function until(): \DateTimeImmutable
    {
        return $this->until;
    }

    /**
     * @return string
     */
    public function reason(): string
    {
        return $this->reason;
    }
}
