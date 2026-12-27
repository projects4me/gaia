<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Limits;

use Gaia\Libraries\Limits\LimitDefinition as L;

/**
 * The one catalog of reliability settings (PP-013, Process Platform — Reliability, capacity and dry run §3; Limits
 * D-001): every key with its unit, default, minimum, system maximum and the layers that may override it.
 *
 * definitions() are the documented values. fromConfig() applies config/limits.php, where the environment may set
 * another default (LIMIT_<KEY>) or maximum (LIMIT_<KEY>_MAX) per key.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Limits
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class LimitCatalog
{
    /**
     * @var LimitDefinition[] keyed by key
     */
    private array $definitions;

    /**
     * @param LimitDefinition[] $definitions
     */
    public function __construct(array $definitions)
    {
        $this->definitions = [];
        foreach ($definitions as $definition) {
            $this->definitions[$definition->key()] = $definition;
        }
    }

    /**
     * The catalog with the documented defaults and maximums.
     *
     * @return self
     */
    public static function documented(): self
    {
        return new self(self::definitions());
    }

    /**
     * The catalog with the environment's defaults and maximums (config/limits.php) over the documented ones.
     *
     * @param array|null $config The `limits` config: key => ['default' => raw|null, 'maximum' => raw|null]; null
     *                           reads it from the DI container
     * @return self
     */
    public static function fromConfig(?array $config = null): self
    {
        if ($config === null) {
            $di = \Phalcon\Di\Di::getDefault();
            $limits = $di !== null && $di->has('config') ? $di->get('config')->get('limits') : null;
            $config = $limits !== null ? $limits->toArray() : [];
        }

        $definitions = [];
        foreach (self::definitions() as $definition) {
            $configured = isset($config[$definition->key()]) && is_array($config[$definition->key()])
                ? $config[$definition->key()]
                : [];
            $maximum = $definition->accept($configured['maximum'] ?? null);
            $default = $definition->accept($configured['default'] ?? null);
            $definitions[] = $definition->withConfigured($default, $maximum);
        }

        return new self($definitions);
    }

    /**
     * The environment variable that sets a key's default, e.g. LIMIT_EXTERNAL_TOTAL_TIMEOUT_SECONDS; its maximum is
     * the same name with _MAX.
     *
     * @param string $key
     * @return string
     */
    public static function envName(string $key): string
    {
        $words = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key);

        return 'LIMIT_' . strtoupper(str_replace('.', '_', $words));
    }

    /**
     * @return string[]
     */
    public function keys(): array
    {
        return array_keys($this->definitions);
    }

    public function has(string $key): bool
    {
        return isset($this->definitions[$key]);
    }

    /**
     * @param string $key
     * @return LimitDefinition
     * @throws UnknownLimit When the key is not in the catalog
     */
    public function get(string $key): LimitDefinition
    {
        if (!isset($this->definitions[$key])) {
            throw new UnknownLimit("There is no limit {$key}.");
        }

        return $this->definitions[$key];
    }

    /**
     * @return LimitDefinition[] keyed by key
     */
    public function all(): array
    {
        return $this->definitions;
    }

    /**
     * The documented settings (§3, and §4.3 for backpressure). The web p95 target, the backoff factor's maximum
     * and the outbound response size (external.responseBytes, agaia-5811) are not in the doc; Limits D-001 records the values chosen.
     *
     * @return LimitDefinition[]
     */
    private static function definitions(): array
    {
        return [
            new L('external.connectTimeoutSeconds', L::UNIT_SECONDS, 3, 1, 10, [L::LAYER_CONNECTOR]),
            new L('external.totalTimeoutSeconds', L::UNIT_SECONDS, 15, 1, 30, [L::LAYER_CONNECTOR, L::LAYER_CONNECTION]),
            new L('external.responseBytes', L::UNIT_BYTES, 5242880, 1, 20971520, [L::LAYER_CONNECTOR]),
            new L('job.timeBudgetSeconds', L::UNIT_SECONDS, 60, 1, 300, [L::LAYER_JOB_KIND]),
            new L('lease.durationSeconds', L::UNIT_SECONDS, 60, 1, 300, [L::LAYER_JOB_KIND]),
            new L('retry.maxAttempts', L::UNIT_COUNT, 8, 1, 20, [L::LAYER_CONNECTOR, L::LAYER_WORKFLOW]),
            new L('retry.windowSeconds', L::UNIT_SECONDS, 86400, 1, 259200, [L::LAYER_CONNECTOR]),
            new L('backoff.baseSeconds', L::UNIT_SECONDS, 2, 1, 3600, [L::LAYER_CONNECTOR]),
            new L('backoff.factor', L::UNIT_FACTOR, 2, 1, 10, [L::LAYER_CONNECTOR]),
            new L('backoff.maxSeconds', L::UNIT_SECONDS, 900, 1, 3600, [L::LAYER_CONNECTOR]),
            new L('circuit.pauseAfterFailures', L::UNIT_COUNT, 5, 1, 20, [L::LAYER_CONNECTOR]),
            new L('circuit.disableAfterFailures', L::UNIT_COUNT, 40, 1, 100, [L::LAYER_CONNECTOR]),
            new L('connection.concurrency', L::UNIT_COUNT, 2, 1, 10, [L::LAYER_CONNECTOR, L::LAYER_CONNECTION]),
            new L('workspace.externalConcurrency', L::UNIT_COUNT, 4, 1, 20, [L::LAYER_WORKSPACE]),
            new L('workflow.runsPerHour', L::UNIT_COUNT, 1000, 1, 10000, [L::LAYER_WORKFLOW]),
            new L('workflow.itemsPerRun', L::UNIT_COUNT, 1000, 1, 10000, [L::LAYER_WORKFLOW]),
            new L('workflow.processingMinutesPer12h', L::UNIT_MINUTES, 60, 1, 360, [L::LAYER_WORKFLOW]),
            new L('chain.maxDepth', L::UNIT_COUNT, 5, 0, 10, [L::LAYER_WORKFLOW]),
            new L('chain.runsPer10Minutes', L::UNIT_COUNT, 20, 1, 100, [L::LAYER_WORKFLOW]),
            new L('inbound.payloadBytes', L::UNIT_BYTES, 1048576, 1, 10485760, [L::LAYER_CONNECTOR]),
            new L('queue.ceiling', L::UNIT_COUNT, 50000, 1, null, []),
            new L('backpressure.webP95Ms', L::UNIT_MILLISECONDS, 1000, 1, 60000, []),
            new L('backpressure.dbPoolPercent', L::UNIT_PERCENT, 80, 1, 100, []),
            // Capacity estimate (Capacity D-001, §6.2): near at or above warn, exceeds above the ceiling.
            new L('capacity.warnPercent', L::UNIT_PERCENT, 70, 1, 100, []),
            new L('capacity.ceilingPercent', L::UNIT_PERCENT, 90, 1, 100, []),
            // Runtime health (Runtime D-020): a machine is calm below this one-minute load per cpu, and a report older
            // than the stale seconds counts as unhealthy.
            new L('agent.health.maxLoadPerCpu', L::UNIT_FACTOR, 0.8, 0.1, 10, []),
            new L('agent.health.staleSeconds', L::UNIT_SECONDS, 180, 1, 3600, []),
            // Agent block retries (Agent runtime D-004): a contention block is retried after contentionMinutes, a
            // service_down block after serviceDownMinutes doubled per retry up to serviceDownMaxMinutes; a retry
            // waiting for a calm or healthy runtime looks again after rearmMinutes. At most maxRetries per issue and
            // signature, and none after windowMinutes from the block's first report: then it is escalated.
            new L('agent.retry.contentionMinutes', L::UNIT_MINUTES, 15, 1, 1440, []),
            new L('agent.retry.serviceDownMinutes', L::UNIT_MINUTES, 15, 1, 1440, []),
            new L('agent.retry.serviceDownMaxMinutes', L::UNIT_MINUTES, 60, 1, 1440, []),
            new L('agent.retry.rearmMinutes', L::UNIT_MINUTES, 5, 1, 120, []),
            new L('agent.retry.maxRetries', L::UNIT_COUNT, 3, 0, 20, []),
            new L('agent.retry.windowMinutes', L::UNIT_MINUTES, 120, 1, 1440, []),
            // Blocker issues (Agent runtime D-005): blocks of different issues with one signature, reported within
            // windowMinutes of each other, share one blocker issue.
            new L('agent.blocker.windowMinutes', L::UNIT_MINUTES, 60, 1, 1440, []),
        ];
    }
}
