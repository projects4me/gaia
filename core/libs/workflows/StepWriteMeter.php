<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Counts the rows the current transaction has written (Workflows D-013): the sum of the inserts, updates and deletes
 * Postgres counts for it in `pg_stat_xact_user_tables`. A step takes the count before and after it runs, and records
 * the difference as its database writes.
 *
 * The figure is a transaction-level tuple count (it includes row versions written by triggers), not the step's own
 * statements.
 *
 * Outside a transaction every statement is its own, so there is nothing to compare and the count is null.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class StepWriteMeter
{
    /**
     * @return int|null The rows written so far in the open transaction; null when none is open.
     */
    public function written()
    {
        $db = \Phalcon\Di\Di::getDefault()->getShared('db');
        if (!$db->isUnderTransaction()) {
            return null;
        }
        // A failed read would abort the step's transaction, so it is not swallowed.
        $row = $db->fetchOne(
            'SELECT COALESCE(SUM(n_tup_ins + n_tup_upd + n_tup_del), 0) AS writes FROM pg_stat_xact_user_tables'
        );

        return $row === false || $row === null ? null : (int) $row['writes'];
    }

    /**
     * The rows written since a count was taken.
     *
     * @param  int|null $before What written() returned before the step.
     * @return int|null Null when either count is unknown.
     */
    public function since($before)
    {
        $now = $before === null ? null : $this->written();

        return $now === null ? null : max(0, $now - $before);
    }
}
