<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use PHPUnit\Framework\TestCase;
use Gaia\MVC\Models\Behaviors\projectaiBehavior;
use Phalcon\Mvc\ModelInterface;

/**
 * Unit tests for projectaiBehavior: the project checks, the one-row-per-project rule, the acting agent rules and
 * the limits.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ProjectaiBehaviorTest extends TestCase
{
    /**
     * @return void
     */
    public function testEnabledWithALiveDelegableAgentOfTheWorkspaceIsAccepted()
    {
        $this->assertTrue($this->create($this->model(['enabled' => 1, 'agentId' => 'agent-1'])));
    }

    /**
     * @return void
     */
    public function testDisabledWithoutAnAgentIsAccepted()
    {
        $this->assertTrue($this->create($this->model(['enabled' => 0])));
    }

    /**
     * @return void
     */
    public function testEnabledWithoutAnAgentIsRefused()
    {
        $this->assertFalse($this->create($this->model(['enabled' => 1], 'agentId')));
        $this->assertFalse($this->create($this->model(['enabled' => 1, 'agentId' => '  '], 'agentId')));
    }

    /**
     * @return void
     */
    public function testAgentFromAnotherWorkspaceIsRefused()
    {
        $found = ['agent' => (object) ['userId' => 'u', 'workspaceId' => 'ws-other', 'delegationScopes' => '["issue.*"]']];

        $this->assertFalse($this->create($this->model(['agentId' => 'agent-1'], 'workspace'), $found));
    }

    /**
     * @return void
     */
    public function testAgentIsRefusedWhenTheProjectHasNoWorkspace()
    {
        $found = ['project' => (object) ['workspaceId' => null]];

        $this->assertFalse($this->create($this->model(['agentId' => 'agent-1'], 'workspace'), $found));
    }

    /**
     * @return void
     */
    public function testNonDelegableAgentIsRefused()
    {
        foreach ([null, '', '[]', ' [] '] as $scopes) {
            $found = ['agent' => (object) ['userId' => 'u', 'workspaceId' => 'ws-1', 'delegationScopes' => $scopes]];
            $this->assertFalse($this->create($this->model(['agentId' => 'agent-1'], 'delegable'), $found));
        }
    }

    /**
     * @return void
     */
    public function testAgentThatIsNotLiveIsRefused()
    {
        $this->assertFalse($this->create($this->model(['agentId' => 'agent-1'], 'not live'), ['user' => null]));
        $this->assertFalse($this->create(
            $this->model(['agentId' => 'agent-1'], 'not live'),
            ['user' => (object) ['accountStatus' => 'disabled']]
        ));
    }

    /**
     * @return void
     */
    public function testUnknownAgentIsRefused()
    {
        $this->assertFalse($this->create($this->model(['agentId' => 'nope'], 'existing agent'), ['agent' => null]));
    }

    /**
     * @return void
     */
    public function testSecondRowForTheSameProjectIsRefused()
    {
        $this->assertFalse($this->create($this->model([], 'already has'), ['other' => (object) ['id' => 'x']]));
    }

    /**
     * @return void
     */
    public function testUnknownProjectIsRefused()
    {
        $this->assertFalse($this->create($this->model([], 'existing project'), ['project' => null]));
    }

    /**
     * @return void
     */
    public function testNegativeLimitIsRefused()
    {
        $this->assertFalse($this->create($this->model(['userRequestsPerHour' => -1], 'userRequestsPerHour')));
        $this->assertFalse($this->create($this->model(['projectRequestsPerHour' => '-5'], 'projectRequestsPerHour')));
        $this->assertFalse($this->create($this->model(['userBudgetUsd' => -0.01], 'userBudgetUsd')));
        $this->assertFalse($this->create($this->model(['projectBudgetUsd' => '-1'], 'projectBudgetUsd')));
    }

    /**
     * @return void
     */
    public function testNonNumericOrFractionalRequestLimitIsRefused()
    {
        $this->assertFalse($this->create($this->model(['userRequestsPerHour' => 1.5], 'userRequestsPerHour')));
        $this->assertFalse($this->create($this->model(['projectRequestsPerHour' => 'many'], 'projectRequestsPerHour')));
        $this->assertFalse($this->create($this->model(['userBudgetUsd' => 'lots'], 'userBudgetUsd')));
    }

    /**
     * @return void
     */
    public function testLimitsOfZeroNullAndBlankAreAccepted()
    {
        $model = $this->model([
            'userRequestsPerHour' => 0,
            'projectRequestsPerHour' => '',
            'userBudgetUsd' => '2.50',
            'projectBudgetUsd' => null,
        ]);

        $this->assertTrue($this->create($model));
        $this->assertSame(0, $model->userRequestsPerHour);
        $this->assertNull($model->projectRequestsPerHour);
        $this->assertSame(2.5, $model->userBudgetUsd);
    }

    /**
     * @return void
     */
    public function testProviderIsLimitedTo50Characters()
    {
        $this->assertTrue($this->create($this->model(['provider' => str_repeat('a', 50)])));
        $this->assertFalse($this->create($this->model(['provider' => str_repeat('a', 51)], 'provider')));
    }

    /**
     * @return void
     */
    public function testProjectCannotChangeOnUpdate()
    {
        $model = $this->model(['projectId' => 'project-2'], 'projectId');
        $model->method('getSnapshotData')->willReturn(['projectId' => 'project-1']);

        $this->assertFalse($this->behavior([])->notify('beforeValidationOnUpdate', $model));
    }

    /**
     * @return void
     */
    public function testUpdateKeepingTheProjectIsChecked()
    {
        $model = $this->model(['enabled' => 1], 'agentId');
        $model->method('getSnapshotData')->willReturn(['projectId' => 'project-1']);

        $this->assertFalse($this->behavior([])->notify('beforeValidationOnUpdate', $model));
    }

    /**
     * @return void
     */
    public function testDelegableScopes()
    {
        $this->assertTrue(projectaiBehavior::isDelegable('["issue.*"]'));
        $this->assertTrue(projectaiBehavior::isDelegable(['issue.*']));
        $this->assertFalse(projectaiBehavior::isDelegable([]));
        $this->assertFalse(projectaiBehavior::isDelegable(null));
    }

    /**
     * @param  ModelInterface $model
     * @param  array          $found
     * @return bool
     */
    private function create($model, array $found = [])
    {
        return $this->behavior($found)->notify('beforeValidationOnCreate', $model);
    }

    /**
     * @param  array $found
     * @return projectaiBehavior
     */
    private function behavior(array $found)
    {
        $found += [
            'project' => (object) ['workspaceId' => 'ws-1'],
            'other' => null,
            'agent' => (object) ['userId' => 'u', 'workspaceId' => 'ws-1', 'delegationScopes' => '["issue.*"]'],
            'user' => (object) ['accountStatus' => 'active'],
        ];
        $behavior = $this->getMockBuilder(projectaiBehavior::class)
            ->onlyMethods(['findProject', 'findOtherForProject', 'findAgent', 'findAgentUser'])
            ->getMock();
        $behavior->method('findProject')->willReturn($found['project']);
        $behavior->method('findOtherForProject')->willReturn($found['other']);
        $behavior->method('findAgent')->willReturn($found['agent']);
        $behavior->method('findAgentUser')->willReturn($found['user']);
        return $behavior;
    }

    /**
     * @param  array       $attributes
     * @param  string|null $expect     Text the one expected message contains (a field name or words); null for none
     * @return ModelInterface
     */
    private function model(array $attributes, $expect = null)
    {
        $model = $this->getMockBuilder(DynamicModelStub::class)
            ->addMethods(['getSnapshotData'])
            ->getMockForAbstractClass();
        if ($expect !== null) {
            $model->expects($this->once())->method('appendMessage')->with(
                $this->callback(function ($message) use ($expect) {
                    return $message->getField() === $expect || str_contains($message->getMessage(), $expect);
                })
            );
        }
        $model->projectId = 'project-1';
        foreach ($attributes as $field => $value) {
            $model->$field = $value;
        }
        return $model;
    }
}
