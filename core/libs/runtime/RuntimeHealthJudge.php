<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Limits\LimitResolver;

/**
 * Judges a runtime's machine from its latest health report (Runtime D-020). Only the runtime's machine knows its Docker,
 * load and running suites, so it reports and Gaia judges, against the limits `agent.health.maxLoadPerCpu` and
 * `agent.health.staleSeconds`.
 *
 * - healthy: a report no older than the stale seconds, Docker healthy and Gaia reachable from the machine. No report,
 *   or a stale one, counts as unhealthy.
 * - calm: healthy, the one-minute load per cpu not above the maximum, and no suite of the repository running.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RuntimeHealthJudge
{
    /**
     * @var RuntimeHealthSource
     */
    private $source;

    /**
     * @var float
     */
    private $maxLoadPerCpu;

    /**
     * @var int
     */
    private $staleSeconds;

    /**
     * @param RuntimeHealthSource $source
     * @param float               $maxLoadPerCpu agent.health.maxLoadPerCpu
     * @param int                 $staleSeconds  agent.health.staleSeconds
     */
    public function __construct(RuntimeHealthSource $source, float $maxLoadPerCpu, int $staleSeconds)
    {
        $this->source = $source;
        $this->maxLoadPerCpu = $maxLoadPerCpu;
        $this->staleSeconds = $staleSeconds;
    }

    /**
     * The judge with the thresholds of the limits catalog.
     *
     * @param  RuntimeHealthSource $source
     * @param  LimitResolver|null  $limits null reads the config
     * @return self
     */
    public static function fromLimits(RuntimeHealthSource $source, ?LimitResolver $limits = null): self
    {
        $limits = $limits ?? LimitResolver::fromConfig();

        return new self(
            $source,
            (float) $limits->effective('agent.health.maxLoadPerCpu'),
            (int) $limits->effective('agent.health.staleSeconds')
        );
    }

    /**
     * @param  string $runtimeId the Serviceclient record id
     * @return bool
     */
    public function isHealthy(string $runtimeId): bool
    {
        return $this->healthyReport($this->source->latest($runtimeId)) !== null;
    }

    /**
     * @param  string $runtimeId the Serviceclient record id
     * @param  string $repo      the repository name a suite would run for
     * @return bool
     */
    public function isCalm(string $runtimeId, string $repo): bool
    {
        $report = $this->healthyReport($this->source->latest($runtimeId));
        if ($report === null) {
            return false;
        }
        if (in_array($repo, $report['runningSuites'], true)) {
            return false;
        }

        return $report['load1'] / max(1, $report['cpuCount']) <= $this->maxLoadPerCpu;
    }

    /**
     * @param  array|null $report
     * @return array|null the report when it is fresh and Docker and Gaia are fine
     */
    private function healthyReport(?array $report): ?array
    {
        if ($report === null || $report['ageSeconds'] > $this->staleSeconds) {
            return null;
        }

        return $report['dockerHealthy'] && $report['gaiaReachable'] ? $report : null;
    }
}
