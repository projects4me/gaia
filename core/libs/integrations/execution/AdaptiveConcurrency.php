<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Execution;

use Gaia\Libraries\Capacity\CostProfiles;
use Gaia\Libraries\Runtime\JobQueue;

/**
 * Adapts a connection's concurrency to how its remote copes (Integrations D-012): additive increase, multiplicative
 * decrease, within the connection's cap. A rate-limited call (429) or a slow one halves the adaptive cap of the key
 * connection:<id>; every HEALTHY_CALLS_PER_STEP healthy calls raise it by 1, until it reaches the cap and is removed.
 *
 * A call is slow when it took more than SLOW_FACTOR times its operation's p95 duration (the nightly cost profile); an
 * operation without a profile is not judged on latency. A healthy call is one that returned and was not slow; a call
 * that failed for another reason neither lowers nor raises the cap (the circuit breaker counts it). Each judgement is
 * one statement on the runtime key (JobQueue), on the caller's connection, so it joins the caller's transaction.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Execution
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AdaptiveConcurrency
{
    /**
     * Healthy calls in a row that raise the adaptive cap by 1.
     */
    public const HEALTHY_CALLS_PER_STEP = 10;

    /**
     * How many times its operation's p95 duration a call may take before it counts as slow.
     */
    public const SLOW_FACTOR = 2;

    private JobQueue $queue;
    private CostProfiles $profiles;

    /**
     * @param JobQueue     $queue    Writes the adaptive caps
     * @param CostProfiles $profiles Reads the operations' p95 durations
     */
    public function __construct(JobQueue $queue, CostProfiles $profiles)
    {
        $this->queue = $queue;
        $this->profiles = $profiles;
    }

    /**
     * Judge a call that returned (an output or a declared business outcome): halve the cap when it was slow, else count
     * it healthy.
     *
     * @param string $connectionId
     * @param string $connectorKey
     * @param string $operation
     * @param int    $durationMs
     * @return void
     */
    public function returned(string $connectionId, string $connectorKey, string $operation, int $durationMs): void
    {
        $key = IntegrationExecuteJob::concurrencyKey($connectionId);
        if ($this->isSlow($connectorKey, $operation, $durationMs)) {
            $this->queue->halveAdaptiveCap($key);
            return;
        }
        $this->queue->countHealthyCall($key, self::HEALTHY_CALLS_PER_STEP);
    }

    /**
     * Judge a call that failed: halve the cap when it was rate-limited or slow.
     *
     * @param string $connectionId
     * @param string $connectorKey
     * @param string $operation
     * @param int    $durationMs
     * @param bool   $rateLimited Whether the remote answered 429 or the connector classed the failure rate-limited
     * @return void
     */
    public function failed(
        string $connectionId,
        string $connectorKey,
        string $operation,
        int $durationMs,
        bool $rateLimited
    ): void {
        if ($rateLimited || $this->isSlow($connectorKey, $operation, $durationMs)) {
            $this->queue->halveAdaptiveCap(IntegrationExecuteJob::concurrencyKey($connectionId));
        }
    }

    /**
     * @param string $connectorKey
     * @param string $operation
     * @param int    $durationMs
     * @return bool Whether the call took more than SLOW_FACTOR times its operation's p95; false without a profile or with a p95 of 0
     */
    private function isSlow(string $connectorKey, string $operation, int $durationMs): bool
    {
        $p95 = $this->profiles->operationP95DurationMs($connectorKey, $operation);

        return $p95 !== null && $p95 > 0 && $durationMs > $p95 * self::SLOW_FACTOR;
    }
}
