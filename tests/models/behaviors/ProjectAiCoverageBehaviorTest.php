<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Agents\WorkspaceAiCoverage;
use Gaia\Libraries\Utils\Savepoint;
use Gaia\MVC\Models\Behaviors\projectAiCoverageBehavior;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ProjectAiCoverageFakeModel.php';

/**
 * Unit tests for projectAiCoverageBehavior: a new or moved project follows its
 * workspace's AI agent, in a savepoint, and a failure never fails the
 * project's write (Docs D-019).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ProjectAiCoverageBehaviorTest extends TestCase
{
    /**
     * A created project joins its workspace's coverage, in a savepoint.
     *
     * @return void
     */
    public function testACreatedProjectJoinsItsWorkspacesCoverage()
    {
        $behavior = $this->behavior(null);

        $this->assertNull($behavior->notify('afterCreate', $this->project()));

        $this->assertSame([['joined', 'p1', 'ws-1']], $behavior->coverageSpy->calls);
        $this->assertSame(1, $behavior->savepoints);
    }

    /**
     * A moved project follows the move, from the workspace it left.
     *
     * @return void
     */
    public function testAMovedProjectFollowsTheMove()
    {
        $behavior = $this->behavior(null);

        $behavior->notify('afterUpdate', $this->project('ws-old'));

        $this->assertSame([['moved', 'p1', 'ws-old', 'ws-1']], $behavior->coverageSpy->calls);
    }

    /**
     * An update that is no move leaves the AI settings alone.
     *
     * @return void
     */
    public function testAnUpdateThatIsNoMoveTouchesNothing()
    {
        $behavior = $this->behavior(null);

        $behavior->notify('afterUpdate', $this->project());

        $this->assertSame([], $behavior->coverageSpy->calls);
    }

    /**
     * A failure is logged and the project's write goes on.
     *
     * @return void
     */
    public function testAFailureIsLoggedAndTheWriteGoesOn()
    {
        global $logger;
        $previous = $logger;
        $logger = new class {
            public $errors = [];

            public function error($message)
            {
                $this->errors[] = $message;
            }
        };

        try {
            $behavior = $this->behavior('The agent is not live.');
            $this->assertNull($behavior->notify('afterCreate', $this->project()));
            $this->assertSame(['projectAiCoverageBehavior | The agent is not live.'], $logger->errors);
        } finally {
            $logger = $previous;
        }
    }

    /**
     * @param  string|null|false $from The workspace a move leaves; false for no move
     * @return ProjectAiCoverageFakeModel
     */
    private function project($from = false)
    {
        return ProjectAiCoverageFakeModel::make($from);
    }

    /**
     * @param  string|null $error What the coverage reports
     * @return projectAiCoverageBehavior
     */
    private function behavior($error)
    {
        $coverage = new class ($error) extends WorkspaceAiCoverage {
            public $calls = [];
            private $error;

            public function __construct($error)
            {
                $this->error = $error;
            }

            public function projectJoined($projectId, $workspaceId)
            {
                $this->calls[] = ['joined', $projectId, $workspaceId];
                return $this->error;
            }

            public function projectMoved($projectId, $fromWorkspaceId, $toWorkspaceId)
            {
                $this->calls[] = ['moved', $projectId, $fromWorkspaceId, $toWorkspaceId];
                return $this->error;
            }
        };

        return new class ($coverage) extends projectAiCoverageBehavior {
            public $coverageSpy;
            public $savepoints = 0;

            public function __construct($coverage)
            {
                $this->coverageSpy = $coverage;
            }

            protected function savepoint($model)
            {
                $this->savepoints++;
                return new class extends Savepoint {
                    public function __construct()
                    {
                    }

                    public function run(callable $work)
                    {
                        return $work();
                    }
                };
            }

            protected function coverage()
            {
                return $this->coverageSpy;
            }
        };
    }
}
