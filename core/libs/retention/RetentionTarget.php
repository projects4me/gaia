<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Retention;

/**
 * One kind of history the retention cleanup removes (PP-007): its name (the key of its period in config/retention.php
 * and of its count in the cleanup's log line), how long its rows are kept, and how one batch of the older rows is
 * deleted. Rows are deleted for good: soft delete would keep them.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Retention
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
interface RetentionTarget
{
    /**
     * @return string
     */
    public function name(): string;

    /**
     * @return int How many days a row is kept.
     */
    public function periodDays(): int;

    /**
     * Deletes at most $limit rows older than the cutoff, with bound parameters.
     *
     * @param  \DateTimeImmutable $cutoff In UTC.
     * @param  int                $limit
     * @return int The rows deleted; fewer than $limit means none are left.
     */
    public function deleteBatch(\DateTimeImmutable $cutoff, int $limit): int;
}
