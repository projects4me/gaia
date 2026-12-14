<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\CascadeLimits;
use Gaia\Libraries\Workflows\RunStatus;
use Gaia\Libraries\Workflows\WorkflowGraphSource;
use Gaia\Libraries\Workflows\WorkflowWalk;
use PHPUnit\Framework\TestCase;

/**
 * The steps limit holds for the whole run: a walk that resumes at a later sequence (after an answer or a timer) has
 * only the steps the run has left.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowStepLimitTest extends TestCase
{
    public function testTheDefaultLimitIsFiveHundredSteps()
    {
        $this->assertSame(500, CascadeLimits::maxRunSteps());
    }

    public function testALoopingRunFailsAtTheLimitAcrossAResume()
    {
        $taken = [];
        $walk = new WorkflowWalk($this->loop());
        $take = function ($node, $sequence) use (&$taken) {
            $taken[] = $sequence;
            return ['status' => RunStatus::COMPLETED, 'port' => 'next', 'error' => null];
        };

        // The run resumes at step 480 after an answer: 21 steps are left, not 500 more.
        list($status, $error) = $walk->from('g', 'a', 480, $take);

        $this->assertSame(RunStatus::FAILED, $status);
        $this->assertStringContainsString('more than 500 steps', $error);
        $this->assertSame(500, end($taken));
        $this->assertCount(21, $taken);
    }

    private function loop(): WorkflowGraphSource
    {
        return new class implements WorkflowGraphSource {
            public function nodes($graphId)
            {
                return [['id' => 'a']];
            }

            public function edges($graphId)
            {
                return [['fromNodeId' => 'a', 'fromPort' => 'next', 'toNodeId' => 'a']];
            }
        };
    }
}
