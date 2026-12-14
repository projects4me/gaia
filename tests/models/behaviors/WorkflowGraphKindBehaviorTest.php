<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Workflows\IntegrationFlowAccess;
use Gaia\Libraries\Workflows\WorkflowKind;
use Gaia\MVC\Models\Behaviors\workflowGraphKindBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for workflowGraphKindBehavior (Workflows D-005): a node or
 * edge of an integration flow is written only with `workspace.update`.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowGraphKindBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    public function testANodeOfAnIntegrationFlowNeedsWorkspaceUpdate()
    {
        $this->expectException(Access::class);

        $this->graphBehavior(false)->notify('beforeValidationOnCreate', $this->model(['workflowId' => 'wf-int']));
    }

    public function testAnEdgeUpdateChecksTheStoredWorkflow()
    {
        $this->expectException(Access::class);

        $this->graphBehavior(false)->notify('beforeValidationOnUpdate',
            $this->model(['workflowId' => 'wf-biz'], ['workflowId' => 'wf-int']));
    }

    public function testANodeOfABusinessWorkflowKeepsTodaysRules()
    {
        $model = $this->model(['workflowId' => 'wf-biz']);

        $this->assertTrue($this->graphBehavior(false)->notify('beforeValidationOnCreate', $model));
    }

    public function testAWorkspaceAdminEditsTheGraphOfAnIntegrationFlow()
    {
        $model = $this->model(['workflowId' => 'wf-int'], ['workflowId' => 'wf-int']);

        $this->assertTrue($this->graphBehavior(true)->notify('beforeValidationOnUpdate', $model));
    }

    /**
     * @param  bool $workspaceAdmin whether the caller holds workspace.update
     * @return workflowGraphKindBehavior
     */
    private function graphBehavior($workspaceAdmin)
    {
        $access = $this->access($workspaceAdmin);

        return new class ($access) extends workflowGraphKindBehavior {
            private $stub;

            public function __construct(IntegrationFlowAccess $stub)
            {
                $this->stub = $stub;
            }

            protected function access()
            {
                return $this->stub;
            }
        };
    }

    /**
     * Access with a fixed `workspace.update` answer; `wf-int` is an
     * integration flow, `wf-biz` a business workflow.
     *
     * @param  bool $workspaceAdmin
     * @return IntegrationFlowAccess
     */
    private function access($workspaceAdmin)
    {
        return new class ($workspaceAdmin) extends IntegrationFlowAccess {
            private $workspaceAdmin;

            public function __construct($workspaceAdmin)
            {
                $this->workspaceAdmin = $workspaceAdmin;
            }

            protected function kindOf($workflowId)
            {
                return $workflowId === 'wf-int' ? WorkflowKind::INTEGRATION_FLOW : WorkflowKind::BUSINESS;
            }

            protected function mayUpdateWorkspaces()
            {
                return $this->workspaceAdmin;
            }
        };
    }
}
