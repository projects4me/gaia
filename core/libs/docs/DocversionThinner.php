<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Docs;

/**
 * Picks the versions of one doc that retention removes (Docs D-010). Pure: it
 * reads no database and no clock, so every step is testable.
 *
 * Named and restore versions are always kept. Auto and checkpoint versions
 * are kept as they are for 24 hours, then one per clock hour up to 7 days,
 * one per day up to 90 days and one per ISO week after that. In each bucket
 * the latest version is kept. Ages and buckets are in UTC, from dateCreated.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Docs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocversionThinner
{
    public const HOUR = 3600;
    public const DAY = 86400;

    /**
     * @param  array              $versions one doc's versions, each ['id', 'kind', 'dateCreated'] (date string or DateTimeInterface, UTC)
     * @param  \DateTimeImmutable $now
     * @return string[] ids to remove
     */
    public function select(array $versions, \DateTimeImmutable $now): array
    {
        $nowTs = $now->getTimestamp();
        $candidates = [];
        $winners = [];
        $restoredFrom = array_map('strval', array_filter(array_column($versions, 'restoredFromId')));
        foreach ($versions as $version) {
            // A restore is kept, and so is the version it points at.
            if (empty($version['dateCreated']) || in_array((string) $version['id'], $restoredFrom, true)) {
                continue;
            }
            if (!in_array($version['kind'], ['auto', 'checkpoint'], true)) {
                continue;
            }
            $created = $this->utc($version['dateCreated']);
            $age = $nowTs - $created->getTimestamp();
            if ($age < self::DAY) {
                continue;
            }
            $candidates[] = (string) $version['id'];
            $bucket = $this->bucket($created, $age);
            $ts = $created->getTimestamp();
            $id = (string) $version['id'];
            $current = $winners[$bucket] ?? null;
            if ($current === null || $ts > $current['ts'] || ($ts === $current['ts'] && strcmp($id, $current['id']) > 0)) {
                $winners[$bucket] = ['id' => $id, 'ts' => $ts];
            }
        }

        $keep = array_column($winners, 'id');

        return array_values(array_diff($candidates, $keep));
    }

    /**
     * @param  \DateTimeImmutable $created
     * @param  int                $age seconds
     * @return string
     */
    private function bucket(\DateTimeImmutable $created, int $age): string
    {
        if ($age < 7 * self::DAY) {
            return 'h' . $created->format('Y-m-d H');
        }
        if ($age < 90 * self::DAY) {
            return 'd' . $created->format('Y-m-d');
        }

        return 'w' . $created->format('o-W');
    }

    /**
     * @param  mixed $value
     * @return \DateTimeImmutable
     */
    private function utc($value): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone($utc);
        }

        return new \DateTimeImmutable((string) $value, $utc);
    }
}
