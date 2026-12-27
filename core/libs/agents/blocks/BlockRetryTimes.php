<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Agents\Blocks;

use Gaia\Libraries\Limits\LimitResolver;

/**
 * When an agent block is retried, from its class, and when it is escalated instead (Agent runtime D-004), with the
 * agent.retry.* limits.
 *
 * - contention: after contentionMinutes.
 * - service_down: after serviceDownMinutes, doubled per retry, at most serviceDownMaxMinutes (15, 30, then 60).
 * - broken and other: never; escalated at once.
 * - Caps: at most maxRetries retries per issue and signature, and none later than windowMinutes after the block was
 *   first reported. A retry that would come after the window is not planned: the block is escalated at once.
 * - A retry waiting for a calm or healthy runtime looks again after rearmMinutes.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Agents\Blocks
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class BlockRetryTimes
{
    private int $contentionMinutes;
    private int $serviceDownMinutes;
    private int $serviceDownMaxMinutes;
    private int $rearmMinutes;
    private int $maxRetries;
    private int $windowMinutes;

    /**
     * @param int $contentionMinutes     agent.retry.contentionMinutes
     * @param int $serviceDownMinutes    agent.retry.serviceDownMinutes
     * @param int $serviceDownMaxMinutes agent.retry.serviceDownMaxMinutes
     * @param int $rearmMinutes          agent.retry.rearmMinutes
     * @param int $maxRetries            agent.retry.maxRetries
     * @param int $windowMinutes         agent.retry.windowMinutes
     */
    public function __construct(
        int $contentionMinutes,
        int $serviceDownMinutes,
        int $serviceDownMaxMinutes,
        int $rearmMinutes,
        int $maxRetries,
        int $windowMinutes
    ) {
        $this->contentionMinutes = $contentionMinutes;
        $this->serviceDownMinutes = $serviceDownMinutes;
        $this->serviceDownMaxMinutes = max($serviceDownMinutes, $serviceDownMaxMinutes);
        $this->rearmMinutes = $rearmMinutes;
        $this->maxRetries = $maxRetries;
        $this->windowMinutes = $windowMinutes;
    }

    /**
     * The times with the limits catalog's values.
     *
     * @param  LimitResolver|null $limits null reads the config
     * @return self
     */
    public static function fromLimits(?LimitResolver $limits = null): self
    {
        $limits = $limits ?? LimitResolver::fromConfig();

        return new self(
            (int) $limits->effective('agent.retry.contentionMinutes'),
            (int) $limits->effective('agent.retry.serviceDownMinutes'),
            (int) $limits->effective('agent.retry.serviceDownMaxMinutes'),
            (int) $limits->effective('agent.retry.rearmMinutes'),
            (int) $limits->effective('agent.retry.maxRetries'),
            (int) $limits->effective('agent.retry.windowMinutes')
        );
    }

    /**
     * When the block's next retry is due, or null when it is escalated at once.
     *
     * @param  string             $class          The block's class.
     * @param  int                $retries        Retries already made on the issue for the signature.
     * @param  string             $firstBlockedAt UTC date and time of the block's first report.
     * @param  \DateTimeImmutable $now
     * @return \DateTimeImmutable|null
     */
    public function nextRetryAt(string $class, int $retries, string $firstBlockedAt, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if ($this->escalation($class, $retries, $firstBlockedAt, $now) !== null) {
            return null;
        }
        $at = $now->modify('+' . $this->delayMinutes($class, $retries) . ' minutes');

        return $at > $this->windowEnd($firstBlockedAt) ? null : $at;
    }

    /**
     * Why the block is escalated rather than retried now, or null when it may be retried.
     *
     * @param  string             $class
     * @param  int                $retries        Retries already made on the issue for the signature.
     * @param  string             $firstBlockedAt UTC date and time of the block's first report.
     * @param  \DateTimeImmutable $now
     * @return string|null
     */
    public function escalation(string $class, int $retries, string $firstBlockedAt, \DateTimeImmutable $now): ?string
    {
        if ($this->delayMinutes($class, $retries) === null) {
            return "a {$class} block is not retried";
        }
        if ($retries >= $this->maxRetries) {
            return "{$retries} of {$this->maxRetries} retries were made";
        }
        if ($now >= $this->windowEnd($firstBlockedAt)) {
            return "the block was first reported more than {$this->windowMinutes} minutes ago";
        }

        return null;
    }

    /**
     * When a retry that waits for a calm or healthy runtime looks again.
     *
     * @param  \DateTimeImmutable $now
     * @return \DateTimeImmutable
     */
    public function rearmAt(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify('+' . $this->rearmMinutes . ' minutes');
    }

    /**
     * @param  string $class
     * @param  int    $retries
     * @return int|null null when the class is never retried
     */
    private function delayMinutes(string $class, int $retries): ?int
    {
        if ($class === 'contention') {
            return $this->contentionMinutes;
        }
        if ($class === 'service_down') {
            $delay = $this->serviceDownMinutes;
            for ($i = 0; $i < $retries && $delay < $this->serviceDownMaxMinutes; $i++) {
                $delay *= 2;
            }
            return min($delay, $this->serviceDownMaxMinutes);
        }

        return null;
    }

    /**
     * @param  string $firstBlockedAt
     * @return \DateTimeImmutable
     */
    private function windowEnd(string $firstBlockedAt): \DateTimeImmutable
    {
        $first = new \DateTimeImmutable($firstBlockedAt, new \DateTimeZone('UTC'));

        return $first->modify('+' . $this->windowMinutes . ' minutes');
    }
}
