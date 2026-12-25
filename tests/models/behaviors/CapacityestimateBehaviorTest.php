<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Capacity\CapacityEstimateRefusal;
use Gaia\Libraries\Capacity\CapacityEstimateRequest;
use Gaia\MVC\Models\Behaviors\capacityestimateBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Tests capacityestimateBehavior (Capacity D-002): the verdict is stored from what the request prepares, a refusal is
 * a validation message on its field, and an estimate is never changed.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityestimateBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    public function testTheVerdictIsStoredFromThePreparedRequest()
    {
        $model = $this->model(['workflowId' => ' wf-1 ', 'verdict' => 'forged']);

        $this->assertTrue($this->behavior([
            'workflowId' => 'wf-1',
            'workflowVersionId' => null,
            'verdict' => '{"verdict":"fits"}',
        ])->notify('beforeValidationOnCreate', $model));
        $this->assertSame('wf-1', $model->workflowId);
        $this->assertNull($model->workflowVersionId);
        $this->assertSame('{"verdict":"fits"}', $model->verdict);
    }

    public function testARefusedRequestIsAValidationMessage()
    {
        $model = $this->model([]);

        $this->assertFalse($this->behavior(new CapacityEstimateRefusal('workflowId', 'workflowId is required.'))
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['workflowId is required.'], $model->messages);
    }

    public function testAnEstimateCannotBeChanged()
    {
        $model = $this->model(['id' => 'c-1']);

        $this->assertFalse($this->behavior([])->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['A capacity estimate cannot be changed.'], $model->messages);
    }

    /**
     * @param  array|CapacityEstimateRefusal $outcome What the request prepares, or the refusal it throws.
     * @return capacityestimateBehavior
     */
    private function behavior($outcome)
    {
        $request = $this->createMock(CapacityEstimateRequest::class);
        if ($outcome instanceof CapacityEstimateRefusal) {
            $request->method('prepare')->willThrowException($outcome);
        } else {
            $request->method('prepare')->willReturn($outcome);
        }

        return new class ($request) extends capacityestimateBehavior {
            private $prepared;

            public function __construct(CapacityEstimateRequest $request)
            {
                $this->prepared = $request;
            }

            protected function request(): CapacityEstimateRequest
            {
                return $this->prepared;
            }
        };
    }
}
