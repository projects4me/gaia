<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Capacity;

use Gaia\Libraries\Capacity\CapacityEstimateRefusal;
use Gaia\Libraries\Capacity\CapacityEstimateRequest;
use Gaia\Libraries\Capacity\CapacityEstimator;
use PHPUnit\Framework\TestCase;

/**
 * Tests of what a Capacityestimate create takes from the request and stores (Capacity D-002), with the estimator
 * stubbed.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Libraries\Capacity
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CapacityEstimateRequestTest extends TestCase
{
    public function testTheDraftIsEstimatedWhenNoVersionIsGiven()
    {
        $estimator = $this->createMock(CapacityEstimator::class);
        $estimator->expects($this->once())->method('estimate')->with('flow', null)->willReturn(['verdict' => 'fits']);

        $prepared = (new CapacityEstimateRequest($estimator))->prepare(' flow ', '');

        $this->assertSame('flow', $prepared['workflowId']);
        $this->assertNull($prepared['workflowVersionId']);
        $this->assertSame(['verdict' => 'fits'], json_decode($prepared['verdict'], true));
    }

    public function testAVersionIsEstimatedWhenGiven()
    {
        $estimator = $this->createMock(CapacityEstimator::class);
        $estimator->expects($this->once())->method('estimate')->with('flow', 'v1')->willReturn(['verdict' => 'near']);

        $prepared = (new CapacityEstimateRequest($estimator))->prepare('flow', 'v1');

        $this->assertSame('v1', $prepared['workflowVersionId']);
    }

    public function testAMissingWorkflowIdIsRefused()
    {
        $estimator = $this->createMock(CapacityEstimator::class);
        $estimator->expects($this->never())->method('estimate');

        try {
            (new CapacityEstimateRequest($estimator))->prepare(null, null);
            $this->fail('expected a refusal');
        } catch (CapacityEstimateRefusal $refusal) {
            $this->assertSame('workflowId', $refusal->field());
        }
    }

    public function testAnUnknownWorkflowIsRefusedOnWorkflowId()
    {
        $estimator = $this->createMock(CapacityEstimator::class);
        $estimator->method('estimate')->willThrowException(new \Gaia\Libraries\Capacity\CapacityTargetNotFound('workflowId', 'No workflow x.'));

        try {
            (new CapacityEstimateRequest($estimator))->prepare('x', null);
            $this->fail('expected a refusal');
        } catch (CapacityEstimateRefusal $refusal) {
            $this->assertSame('workflowId', $refusal->field());
        }
    }

    public function testAnUnknownVersionIsRefusedOnTheVersionField()
    {
        $estimator = $this->createMock(CapacityEstimator::class);
        $estimator->method('estimate')->willThrowException(new \Gaia\Libraries\Capacity\CapacityTargetNotFound('workflowVersionId', 'No version v of workflow x.'));

        try {
            (new CapacityEstimateRequest($estimator))->prepare('x', 'v');
            $this->fail('expected a refusal');
        } catch (CapacityEstimateRefusal $refusal) {
            $this->assertSame('workflowVersionId', $refusal->field());
        }
    }

    public function testAVersionIdOfTheWrongShapeIsRefused()
    {
        $estimator = $this->createMock(CapacityEstimator::class);
        $estimator->expects($this->never())->method('estimate');

        foreach ([['v'], false, 5] as $shape) {
            try {
                (new CapacityEstimateRequest($estimator))->prepare('x', $shape);
                $this->fail('expected a refusal');
            } catch (CapacityEstimateRefusal $refusal) {
                $this->assertSame('workflowVersionId', $refusal->field());
            }
        }
    }
}
