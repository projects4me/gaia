<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * One IANA timezone's offsets (Transform D-011): the local wall-clock fields of
 * an instant, and the instant of local fields. Only the zone's UTC offset at
 * an instant comes from the tz database; the rest is integer arithmetic the
 * JavaScript library repeats with Intl.
 *
 * Local fields that do not exist (a DST gap) or exist twice (a DST overlap)
 * resolve like Temporal's `compatible`: a gap moves forward by its length, an
 * overlap takes the earlier instant. `instant(..., true)` refuses a gap instead.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class TimeZoneRules
{
    /**
     * @var \DateTimeZone
     */
    private $zone;

    /**
     * @param \DateTimeZone $zone
     */
    private function __construct(\DateTimeZone $zone)
    {
        $this->zone = $zone;
    }

    /**
     * @param string $name An IANA name such as `Europe/Berlin`, or `UTC`
     * @return TimeZoneRules|null Null when the name is not an IANA zone (offsets and abbreviations are not)
     */
    public static function named(string $name): ?TimeZoneRules
    {
        static $names = null;
        $names ??= array_flip(\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC));
        if (!isset($names[$name]) || preg_match('#^(UTC|[A-Za-z_]+(/[A-Za-z0-9_+\-]+)+)$#D', $name) !== 1) {
            return null;
        }

        return new self(new \DateTimeZone($name));
    }

    /**
     * @param int $epochMs
     * @return int The zone's offset from UTC in seconds at the instant, truncated to whole minutes
     *             (historical local mean times such as Berlin's +00:53:28 have seconds an ISO offset
     *             cannot write; dropping them everywhere keeps the written offset and the local time
     *             naming the same instant)
     */
    public function offsetAt(int $epochMs): int
    {
        $seconds = Calendar::floorDiv($epochMs, 1000);

        return intdiv($this->zone->getOffset(new \DateTimeImmutable('@' . $seconds)), 60) * 60;
    }

    /**
     * @param int $epochMs
     * @return array The local fields of the instant, with `weekday`
     */
    public function local(int $epochMs): array
    {
        return Calendar::fromEpochMs($epochMs + $this->offsetAt($epochMs) * 1000);
    }

    /**
     * The instant of local fields.
     *
     * @param array $fields     Local fields; missing time fields are 0
     * @param bool  $refuseGaps Return null for local fields in a DST gap instead of moving forward
     * @return int|null Epoch milliseconds
     */
    public function instant(array $fields, bool $refuseGaps = false): ?int
    {
        $wall = Calendar::toEpochMs($fields);
        $before = $wall - $this->offsetAt($wall - Calendar::DAY_MS) * 1000;
        $after = $wall - $this->offsetAt($wall + Calendar::DAY_MS) * 1000;
        $valid = array_filter([$before, $after], fn (int $candidate) => $this->offsetAt($candidate) * 1000 === $wall - $candidate);
        if ($valid !== []) {
            return min($valid);
        }

        return $refuseGaps ? null : $before;
    }
}
