<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Clock;

use Gaia\Libraries\Meta\ViewSettings;
use Gaia\Libraries\Runtime\RuntimeConfig;

/**
 * The graces the overdue view (`runtime_overdue`, Clock D-003) is built with, read through RuntimeConfig from
 * `runtime.overdue` and `runtime.heartbeatDeadlineSeconds` (PP-013).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Clock
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class OverdueViewSettings implements ViewSettings
{
    /**
     * @var RuntimeConfig
     */
    private $config;

    /**
     * @param RuntimeConfig|null $config The configured runtime settings by default
     */
    public function __construct(?RuntimeConfig $config = null)
    {
        $this->config = $config ?? RuntimeConfig::fromSettings();
    }

    /**
     * {@inheritdoc}
     */
    public function values(): array
    {
        return [
            'scheduleGraceSeconds' => $this->config->overdueScheduleGraceSeconds(),
            'leaseGraceSeconds' => $this->config->overdueLeaseGraceSeconds(),
            'heartbeatDeadlineSeconds' => $this->config->heartbeatDeadlineSeconds(),
        ];
    }
}
