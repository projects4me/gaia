<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Db\Enum;

/**
 * The budget of a chain of runs (Workflows D-003): a chain may create at
 * most CascadeLimits::chainBudget() runs within the window
 * (CascadeLimits::chainWindowMinutes()). It counts the runs of the chain in
 * workflow_runs through the (chain, dateCreated) index. The count is taken before the run is
 * written, so parallel dispatchers may overshoot the budget by their number: it
 * is a soft limit. It counts deleted runs and the root run too.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ChainBudget
{
    /**
     * @var AdapterInterface
     */
    private $db;

    /**
     * @var int
     */
    private $budget;

    /**
     * @var int
     */
    private $windowMinutes;

    /**
     * @param AdapterInterface $db            The connection of the caller's transaction.
     * @param int|null         $budget        Runs per window; the configured budget when null.
     * @param int|null         $windowMinutes The window; the configured one when null.
     */
    public function __construct(AdapterInterface $db, $budget = null, $windowMinutes = null)
    {
        $this->db = $db;
        $this->budget = $budget === null ? CascadeLimits::chainBudget() : max(1, (int) $budget);
        $this->windowMinutes = $windowMinutes === null ? CascadeLimits::chainWindowMinutes() : max(1, (int) $windowMinutes);
    }

    /**
     * Whether the chain already has its budget of runs created in the window.
     *
     * @param  string|null $chain The chain's root run; null for a run that starts its own chain.
     * @return bool
     */
    public function exhausted($chain)
    {
        if ($chain === null || $chain === '') {
            return false;
        }
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS runs FROM workflow_runs WHERE chain = ? AND "dateCreated" > ?',
            Enum::FETCH_ASSOC,
            [(string) $chain, gmdate('Y-m-d H:i:s', time() - $this->windowMinutes * 60)]
        );

        return (int) ($row['runs'] ?? 0) >= $this->budget;
    }
}
