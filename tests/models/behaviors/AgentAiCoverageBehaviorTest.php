<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Agents\AgentAiCoverage;
use Gaia\Libraries\Agents\WorkspaceAiCoverage;
use Gaia\MVC\Models\Behaviors\agentAiCoverageBehavior;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AgentAiCoverageFakeModel.php';

/**
 * Unit tests for agentAiCoverageBehavior: an agent's AI-for-all-projects
 * switch is checked before the save and the projects' AI settings follow it
 * after the save (Docs D-019).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentAiCoverageBehaviorTest extends TestCase
{
    /**
     * An agent created with it on is checked, stored as on, and covers its workspace after the save.
     *
     * @return void
     */
    public function testCreatingWithItOnCoversTheWorkspace()
    {
        $behavior = $this->behavior();
        $model = AgentAiCoverageFakeModel::make(['aiAllProjects' => 'true']);

        $this->assertTrue($behavior->notify('beforeValidationOnCreate', $model));
        $this->assertSame('1', $model->aiAllProjects);
        $this->assertSame(1, $behavior->adminChecks);
        $this->assertSame(1, $behavior->ruleSpy->errorChecks);

        $behavior->notify('afterCreate', $model);
        $this->assertSame([['apply', 'agent-1']], $behavior->coverageSpy->calls);
    }

    /**
     * An agent created with it off needs no admin and touches no project.
     *
     * @return void
     */
    public function testCreatingWithItOffTouchesNothing()
    {
        $behavior = $this->behavior(['admin' => false]);
        $model = AgentAiCoverageFakeModel::make([]);

        $this->assertTrue($behavior->notify('beforeValidationOnCreate', $model));
        $this->assertSame('0', $model->aiAllProjects);

        $behavior->notify('afterCreate', $model);
        $this->assertSame([], $behavior->coverageSpy->calls);
        $this->assertSame(0, $behavior->ruleSpy->errorChecks);
    }

    /**
     * Turning it on without being a workspace admin throws (403).
     *
     * @return void
     */
    public function testTurningItOnNeedsAWorkspaceAdmin()
    {
        $this->expectException(Access::class);

        $this->behavior(['admin' => false])->notify(
            'beforeValidationOnUpdate',
            AgentAiCoverageFakeModel::make(['aiAllProjects' => true], ['aiAllProjects' => false])
        );
    }

    /**
     * Turning it off without being a workspace admin throws too.
     *
     * @return void
     */
    public function testTurningItOffNeedsAWorkspaceAdmin()
    {
        $this->expectException(Access::class);

        $this->behavior(['admin' => false])->notify(
            'beforeValidationOnUpdate',
            AgentAiCoverageFakeModel::make(['aiAllProjects' => false], ['aiAllProjects' => true])
        );
    }

    /**
     * An agent the rule refuses is not saved, with the message on aiAllProjects.
     *
     * @return void
     */
    public function testARefusedAgentIsNotSaved()
    {
        $behavior = $this->behavior(['error' => AgentAiCoverage::TAKEN]);
        $model = AgentAiCoverageFakeModel::make(['aiAllProjects' => true]);

        $this->assertFalse($behavior->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['aiAllProjects'], $model->messages);
    }

    /**
     * Turning it on in an update covers the workspace; turning it off withdraws the agent.
     *
     * @return void
     */
    public function testFlippingItInAnUpdateFollows()
    {
        $behavior = $this->behavior();
        $on = AgentAiCoverageFakeModel::make(['aiAllProjects' => true], ['aiAllProjects' => false, 'delegationScopes' => '["doc.get"]']);
        $off = AgentAiCoverageFakeModel::make(['aiAllProjects' => false], ['aiAllProjects' => true, 'delegationScopes' => '["doc.get"]']);

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $on));
        $behavior->notify('afterUpdate', $on);
        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $off));
        $behavior->notify('afterUpdate', $off);

        $this->assertSame([['apply', 'agent-1'], ['withdraw', 'agent-1']], $behavior->coverageSpy->calls);
        $this->assertSame(1, $behavior->ruleSpy->errorChecks);
    }

    /**
     * An update that leaves it as it is needs no admin and touches no project.
     *
     * @return void
     */
    public function testAnUpdateThatKeepsItTouchesNothing()
    {
        $behavior = $this->behavior(['admin' => false]);
        $model = AgentAiCoverageFakeModel::make(['aiAllProjects' => true, 'name' => 'x'], ['aiAllProjects' => true, 'delegationScopes' => '["doc.get"]']);

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $model));
        $behavior->notify('afterUpdate', $model);

        $this->assertSame([], $behavior->coverageSpy->calls);
        $this->assertSame(0, $behavior->ruleSpy->errorChecks);
    }

    /**
     * While it is on, changing the delegation scopes is checked again.
     *
     * @return void
     */
    public function testChangingTheScopesWhileOnIsChecked()
    {
        $behavior = $this->behavior(['error' => AgentAiCoverage::NOT_DELEGABLE]);
        $model = AgentAiCoverageFakeModel::make(
            ['aiAllProjects' => true, 'delegationScopes' => '[]'],
            ['aiAllProjects' => true, 'delegationScopes' => '["doc.get"]']
        );

        $this->assertFalse($behavior->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['aiAllProjects'], $model->messages);
    }

    /**
     * Deleting the agent skips the checks and withdraws it from its projects.
     *
     * @return void
     */
    public function testDeletingWithdrawsTheAgent()
    {
        $behavior = $this->behavior(['admin' => false, 'error' => 'refused']);
        $model = AgentAiCoverageFakeModel::make(['aiAllProjects' => true, 'deleted' => '1'], ['aiAllProjects' => true]);
        $model->isDeleting = true;

        $this->assertTrue($behavior->notify('beforeValidationOnUpdate', $model));
        $behavior->notify('afterUpdate', $model);

        $this->assertSame([['withdraw', 'agent-1']], $behavior->coverageSpy->calls);
    }

    /**
     * @param  array $state admin (bool), error (string|null)
     * @return agentAiCoverageBehavior
     */
    private function behavior(array $state = [])
    {
        $state += ['admin' => true, 'error' => null];

        $rule = new class ($state) extends AgentAiCoverage {
            public $errorChecks = 0;
            private $state;

            public function __construct(array $state)
            {
                $this->state = $state;
            }

            public function error($agent)
            {
                $this->errorChecks++;
                return $this->state['error'];
            }
        };

        $coverage = new class extends WorkspaceAiCoverage {
            public $calls = [];

            public function __construct()
            {
            }

            public function apply($agent)
            {
                $this->calls[] = ['apply', $agent->id];
            }

            public function withdraw($agentId)
            {
                $this->calls[] = ['withdraw', $agentId];
            }
        };

        return new class ($rule, $coverage, $state['admin']) extends agentAiCoverageBehavior {
            public $ruleSpy;
            public $coverageSpy;
            public $adminChecks = 0;
            private $admin;

            public function __construct($rule, $coverage, $admin)
            {
                $this->ruleSpy = $rule;
                $this->coverageSpy = $coverage;
                $this->admin = $admin;
            }

            protected function callerIsWorkspaceAdmin()
            {
                $this->adminChecks++;
                return $this->admin;
            }

            protected function rule()
            {
                return $this->ruleSpy;
            }

            protected function coverage()
            {
                return $this->coverageSpy;
            }
        };
    }
}
