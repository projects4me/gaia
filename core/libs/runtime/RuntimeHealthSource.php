<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * Where the judge reads a runtime's latest health report from.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface RuntimeHealthSource
{
    /**
     * @param  string $runtimeId the Serviceclient record id
     * @return array|null dockerHealthy, load1, cpuCount, memAvailablePercent, runningSuites (string[]), gaiaReachable
     *                    and ageSeconds of the latest report; null when the runtime never reported
     */
    public function latest(string $runtimeId): ?array;
}
