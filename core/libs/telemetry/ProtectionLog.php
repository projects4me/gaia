<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use Phalcon\Logger\LoggerInterface;

/**
 * Writes one structured line per protection event (Process Platform — Observability §4.1; PP-007), from which the
 * Loki rules in observability/rules/gaia-protections.yaml build the metrics, panels and alerts:
 *
 * - `circuit.transition`: a connection's circuit changed state: connection_id, connector, from, to (closed, open or
 *   disabled).
 * - `ratelimit.wait`: a call waited for its connector's token bucket: connector, connection_id, wait_seconds.
 * - `workflow.budget_refused`: a workflow start was refused by its budget: workflow_id, reason (budget_runs or
 *   budget_time).
 * - `backpressure.state`: the core's pressure was sampled while not normal, or went back to normal: state (on or
 *   off), level (pressured or ceiling, normal when off) and reasons (comma separated reason codes).
 * - `bulk.refused`: a bulk job was refused at the queue ceiling: queued, ceiling.
 *
 * Ids stay in the lines and never become metric labels. A failed log write never fails the work it reports on.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ProtectionLog
{
    public const CIRCUIT = 'circuit.transition';
    public const RATE_LIMIT_WAIT = 'ratelimit.wait';
    public const BUDGET_REFUSED = 'workflow.budget_refused';
    public const BACKPRESSURE = 'backpressure.state';
    public const BULK_REFUSED = 'bulk.refused';

    private ?LoggerInterface $logger;

    /**
     * @param LoggerInterface|null $logger The application logger; the global one when null
     */
    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger;
    }

    /**
     * @param string $connectionId
     * @param string $connector The connector key
     * @param string $from closed, open or disabled
     * @param string $to closed, open or disabled
     * @return void
     */
    public function circuit(string $connectionId, string $connector, string $from, string $to): void
    {
        $this->write(self::CIRCUIT, [
            'connection_id' => $connectionId,
            'connector' => $connector,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * @param string $connector The connector key
     * @param string $connectionId
     * @param string $waitSeconds When the next call is due, in seconds
     * @return void
     */
    public function rateLimitWait(string $connector, string $connectionId, string $waitSeconds): void
    {
        $this->write(self::RATE_LIMIT_WAIT, [
            'connector' => $connector,
            'connection_id' => $connectionId,
            'wait_seconds' => $waitSeconds,
        ]);
    }

    /**
     * @param string $workflowId
     * @param string $reason WorkflowBudget::RUNS or TIME
     * @return void
     */
    public function budgetRefused(string $workflowId, string $reason): void
    {
        $this->write(self::BUDGET_REFUSED, ['workflow_id' => $workflowId, 'reason' => $reason]);
    }

    /**
     * @param string $state on or off
     * @param string $level pressured, ceiling or normal
     * @param string[] $reasons Reason codes
     * @return void
     */
    public function backpressure(string $state, string $level, array $reasons): void
    {
        $this->write(self::BACKPRESSURE, [
            'state' => $state,
            'level' => $level,
            'reasons' => implode(',', $reasons),
        ]);
    }

    /**
     * @param int $queued
     * @param int $ceiling
     * @return void
     */
    public function bulkRefused(int $queued, int $ceiling): void
    {
        $this->write(self::BULK_REFUSED, ['queued' => $queued, 'ceiling' => $ceiling]);
    }

    /**
     * @param string $event
     * @param array $context
     * @return void
     */
    private function write(string $event, array $context): void
    {
        global $logger;

        $target = $this->logger ?? $logger;
        if ($target === null) {
            return;
        }
        try {
            $target->info($event, ['event' => $event] + $context);
        } catch (\Throwable $e) {
            // Telemetry never fails the work it reports on.
        }
    }
}
