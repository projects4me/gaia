<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * A job ran past its kind's time budget (Runtime D-004): its writes are rolled back and it is retried like any
 * retryable failure (Runtime D-003).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobTimeBudgetExceeded extends RetryableJobError
{
    /**
     * @param string $kind
     * @param int $budgetSeconds
     */
    public function __construct(string $kind, int $budgetSeconds)
    {
        parent::__construct("The job ran past the {$budgetSeconds} s time budget of the kind '{$kind}'.");
    }
}
