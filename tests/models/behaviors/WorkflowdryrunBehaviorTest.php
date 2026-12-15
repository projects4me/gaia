<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Security\Acl;
use Gaia\Libraries\Workflows\DryRunRefusal;
use Gaia\Libraries\Workflows\DryRunRequest;
use Gaia\MVC\Models\Behaviors\workflowdryrunBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Tests workflowdryrunBehavior (Workflows D-014): a dry run is stored queued with the payload built at the request, a
 * refused request is a validation message, a sample outside the caller's projects is a 403, and a dry run is never
 * changed.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowdryrunBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    public function testARequestIsStoredQueuedWithThePreparedPayload()
    {
        $model = $this->model([
            'workflowId' => ' wf-1 ',
            'source' => ' draft ',
            'sample' => ['entityId' => 'i-1'],
            'status' => 'done',
            'result' => 'forged',
        ]);

        $this->assertTrue($this->behavior(['sample' => '{"s":1}', 'outcomes' => '{}', 'payload' => '{"p":1}', 'projectId' => 'p1'])
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame('wf-1', $model->workflowId);
        $this->assertSame('draft', $model->source);
        $this->assertSame('{"s":1}', $model->sample);
        $this->assertSame('{"p":1}', $model->payload);
        $this->assertSame('queued', $model->status);
        $this->assertNull($model->result);
    }

    public function testARefusedRequestIsAValidationMessage()
    {
        $model = $this->model(['workflowId' => 'wf-1']);

        $this->assertFalse($this->behavior(new DryRunRefusal('source must be draft or a version id.', 422))
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['source must be draft or a version id.'], $model->messages);
    }

    public function testASampleOutsideTheCallersProjectsIsDenied()
    {
        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())->method('assertProjectIdInScope')->with('p9')
            ->willThrowException(new \Gaia\Exception\Access('Access Denied'));

        $this->expectException(\Gaia\Exception\Access::class);

        $this->behavior(['sample' => '{}', 'outcomes' => '{}', 'payload' => '{}', 'projectId' => 'p9'], $acl)
            ->notify('beforeValidationOnCreate', $this->model(['workflowId' => 'wf-1', 'source' => 'draft']));
    }

    public function testADryRunCannotBeChanged()
    {
        $model = $this->model(['id' => 'd-1']);

        $this->assertFalse($this->behavior([])->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['A workflow dry run cannot be changed.'], $model->messages);
    }

    /**
     * @param  array|DryRunRefusal $outcome What the request prepares, or the refusal it throws.
     * @param  Acl|null            $acl
     * @return workflowdryrunBehavior
     */
    private function behavior($outcome, ?Acl $acl = null)
    {
        $request = $this->createMock(DryRunRequest::class);
        if ($outcome instanceof DryRunRefusal) {
            $request->method('prepare')->willThrowException($outcome);
        } else {
            $request->method('prepare')->willReturn($outcome);
        }

        return new class ($request, $acl) extends workflowdryrunBehavior {
            private $prepared;
            private $guard;

            public function __construct(DryRunRequest $request, ?Acl $acl)
            {
                $this->prepared = $request;
                $this->guard = $acl;
            }

            protected function request(): DryRunRequest
            {
                return $this->prepared;
            }

            protected function acl()
            {
                return $this->guard;
            }
        };
    }
}
