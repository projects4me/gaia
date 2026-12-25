<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Capacity\CapacityEstimator;
use Gaia\Libraries\Capacity\PublishCapacityCheck;

/**
 * Builds the PublishCapacityCheck the workflow publish tests share: its estimator gives a fixed verdict (or throws)
 * and counts the estimates it made.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
trait CapacityCheckStub
{
    /**
     * @var int How many estimates the stub estimator made
     */
    private $estimates = 0;

    /**
     * @param  string|\Throwable $verdict fits, near or exceeds, or what the estimator throws
     * @return PublishCapacityCheck
     */
    private function capacityCheck($verdict = 'fits'): PublishCapacityCheck
    {
        $count = function () {
            $this->estimates++;
        };

        return new PublishCapacityCheck(new class ($verdict, $count) extends CapacityEstimator {
            private $verdict;
            private $count;

            public function __construct($verdict, callable $count)
            {
                $this->verdict = $verdict;
                $this->count = $count;
            }

            public function estimate(string $workflowId, ?string $versionId, ?\DateTimeImmutable $now = null): array
            {
                ($this->count)();
                if ($this->verdict instanceof \Throwable) {
                    throw $this->verdict;
                }

                return [
                    'verdict' => $this->verdict,
                    'advice' => $this->verdict === 'exceeds' ? ['Lower the schedule.'] : [],
                ];
            }
        });
    }
}
