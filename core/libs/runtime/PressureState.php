<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * How loaded the core is, as CorePressure last sampled it (Reliability §4.3): normal, pressured (web p95 sustained
 * above its target, or the database pool near full) or ceiling (the queue holds as many jobs as it may), with the
 * reasons. Immutable.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class PressureState
{
    public const NORMAL = 'normal';
    public const PRESSURED = 'pressured';
    public const CEILING = 'ceiling';

    public const REASON_WEB_P95 = 'webP95';
    public const REASON_DB_POOL = 'dbPool';
    public const REASON_QUEUE_CEILING = 'queueCeiling';

    /**
     * @var string
     */
    private $level;

    /**
     * @var array<string, string> reason code => what was seen
     */
    private $reasons;

    /**
     * The level follows from the reasons: the queue ceiling wins, any other reason is pressure, none is normal.
     *
     * @param array<string, string> $reasons reason code => what was seen
     */
    public function __construct(array $reasons = [])
    {
        $this->reasons = $reasons;
        if (isset($reasons[self::REASON_QUEUE_CEILING])) {
            $this->level = self::CEILING;
        } elseif ($reasons !== []) {
            $this->level = self::PRESSURED;
        } else {
            $this->level = self::NORMAL;
        }
    }

    public static function normal(): self
    {
        return new self();
    }

    /**
     * normal, pressured or ceiling.
     *
     * @return string
     */
    public function level(): string
    {
        return $this->level;
    }

    /**
     * Why the core is not normal: reason code => what was seen. Empty when normal.
     *
     * @return array<string, string>
     */
    public function reasons(): array
    {
        return $this->reasons;
    }

    /**
     * Whether workers should slow down: pressured or at the ceiling.
     *
     * @return bool
     */
    public function isUnderPressure(): bool
    {
        return $this->level !== self::NORMAL;
    }

    /**
     * Whether the queue is at its ceiling.
     *
     * @return bool
     */
    public function isAtCeiling(): bool
    {
        return $this->level === self::CEILING;
    }
}
