<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Workflows\IntegrationFlowAccess;
use Gaia\Libraries\Workflows\WorkflowKind;
use Gaia\MVC\Models\Behaviors\workflowKindBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for workflowKindBehavior (Workflows D-005): business by
 * default, a known kind, never changed, and integration flows written only
 * with `workspace.update`.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowKindBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    public function testCreateDefaultsToBusiness()
    {
        $model = $this->model(['name' => 'Triage']);

        $this->assertTrue($this->behavior(false)->notify('beforeValidationOnCreate', $model));
        $this->assertSame(WorkflowKind::BUSINESS, $model->kind);
    }

    public function testCreateRefusesAnUnknownKind()
    {
        $model = $this->model(['kind' => 'etl']);

        $this->assertFalse($this->behavior(true)->notify('beforeValidationOnCreate', $model));
        $this->assertSame([WorkflowKind::UNKNOWN], $model->messages);
    }

    public function testCreatingAnIntegrationFlowNeedsWorkspaceUpdate()
    {
        $this->expectException(Access::class);
        $this->expectExceptionMessage(IntegrationFlowAccess::NOT_ALLOWED);

        $this->behavior(false)->notify('beforeValidationOnCreate', $this->model(['kind' => 'integration_flow']));
    }

    public function testAWorkspaceAdminCreatesAnIntegrationFlow()
    {
        $model = $this->model(['kind' => 'integration_flow']);

        $this->assertTrue($this->behavior(true)->notify('beforeValidationOnCreate', $model));
    }

    public function testUpdateCannotChangeTheKind()
    {
        $model = $this->model(['kind' => 'integration_flow'], ['kind' => 'business']);

        $this->assertFalse($this->behavior(true)->notify('beforeValidationOnUpdate', $model));
        $this->assertSame([WorkflowKind::FIXED], $model->messages);
    }

    public function testUpdateRefusesAKindThatIsNotAString()
    {
        $model = $this->model(['kind' => ['business']], ['kind' => 'business']);

        $this->assertFalse($this->behavior(true)->notify('beforeValidationOnUpdate', $model));
        $this->assertSame([WorkflowKind::FIXED], $model->messages);
    }

    public function testABusinessWorkflowKeepsTodaysRules()
    {
        $model = $this->model(['kind' => 'business', 'name' => 'Renamed'], ['kind' => 'business']);

        $this->assertTrue($this->behavior(false)->notify('beforeValidationOnUpdate', $model));
    }

    public function testEditingAnIntegrationFlowNeedsWorkspaceUpdate()
    {
        $this->expectException(Access::class);

        $this->behavior(false)->notify('beforeValidationOnUpdate',
            $this->model(['kind' => 'integration_flow', 'name' => 'Sync'], ['kind' => 'integration_flow']));
    }

    public function testDeletingAnIntegrationFlowNeedsWorkspaceUpdate()
    {
        $this->expectException(Access::class);

        $this->behavior(false)->notify('beforeValidationOnUpdate',
            $this->model(['kind' => 'integration_flow', 'isDeleting' => true], ['kind' => 'integration_flow']));
    }

    /**
     * @param  bool $workspaceAdmin whether the caller holds workspace.update
     * @return workflowKindBehavior
     */
    private function behavior($workspaceAdmin)
    {
        $access = $this->access($workspaceAdmin);

        return new class ($access) extends workflowKindBehavior {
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
