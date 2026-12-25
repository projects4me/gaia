<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Exception\CapacityRefused;
use Gaia\Libraries\Capacity\PublishCapacityCheck;
use Gaia\Libraries\Transform\TransformCatalog;
use Gaia\Libraries\Workflows\WorkflowPublication;
use Gaia\Libraries\Workflows\WorkflowPublisher;
use Gaia\MVC\Models\Behaviors\workflowversionBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for workflowversionBehavior: a version is published for an existing workflow with a project, from a
 * draft that runs and differs from the latest version and whose projected load is accepted, and is never changed.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowversionBehaviorTest extends TestCase
{
    use WorkflowModelStub;
    use CapacityCheckStub;

    public function testAChangedDraftIsStampedAsTheNextNumber()
    {
        $model = $this->model(['workflowId' => ' wf-1 ', 'number' => 99, 'graphHash' => 'forged']);

        $this->assertTrue($this->behavior(new WorkflowPublication(['nodes' => [], 'edges' => []], 'new', [], $this->latest(3)))
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame('wf-1', $model->workflowId);
        $this->assertSame(4, $model->number);
        $this->assertSame('new', $model->graphHash);
        $this->assertSame('{"nodes":[],"edges":[]}', $model->graph);
        $this->assertSame('user-1', $model->publishedBy);
        $this->assertSame(TransformCatalog::VERSION, $model->transformCatalogVersion);
    }

    public function testAnUnchangedDraftIsRefused()
    {
        $model = $this->model(['workflowId' => 'wf-1']);

        $this->assertFalse($this->behavior(new WorkflowPublication([], 'same', [], $this->latest(3)))
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['No changes since version 3.'], $model->messages);
    }

    public function testADraftThatDoesNotRunIsRefused()
    {
        $model = $this->model(['workflowId' => 'wf-1']);

        $this->assertFalse($this->behavior(new WorkflowPublication([], 'x', ['A workflow needs exactly one trigger; it has 0.'], null))
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['A workflow needs exactly one trigger; it has 0.'], $model->messages);
    }

    public function testThePlanCarriedByTheRowIsUsedAsItIs()
    {
        $model = $this->model(['workflowId' => 'wf-1', 'capacityVerdict' => '{"verdict":"fits","confirmedBy":null}']);
        $model->publication = new WorkflowPublication([], 'carried', [], null, 6);

        $this->assertTrue($this->behavior(new WorkflowPublication([], 'same', [], $this->latest(3)), 'exceeds')
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame(7, $model->number);
        $this->assertSame('carried', $model->graphHash);
        $this->assertSame(0, $this->estimates, 'The activation that carried the plan already checked the load.');
        $this->assertSame('{"verdict":"fits","confirmedBy":null}', $model->capacityVerdict);
    }

    public function testAFittingDraftStoresItsVerdict()
    {
        $model = $this->model(['workflowId' => 'wf-1', 'capacityVerdict' => 'forged']);

        $this->assertTrue($this->behavior(new WorkflowPublication([], 'new', [], null))
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['verdict' => 'fits', 'advice' => [], 'confirmedBy' => null], json_decode($model->capacityVerdict, true));
    }

    public function testADraftNearTheLimitIsRefusedUntilConfirmed()
    {
        $model = $this->model(['workflowId' => 'wf-1']);
        try {
            $this->behavior(new WorkflowPublication([], 'new', [], null), 'near')->notify('beforeValidationOnCreate', $model);
            $this->fail('A load near the limit was published without a confirmation.');
        } catch (CapacityRefused $refusal) {
            $this->assertSame(409, $refusal->getCode());
        }

        $confirmed = $this->model(['workflowId' => 'wf-1', 'confirmLoad' => true]);
        $this->assertTrue($this->behavior(new WorkflowPublication([], 'new', [], null), 'near')
            ->notify('beforeValidationOnCreate', $confirmed));
        $this->assertSame(1, $confirmed->number);
        $this->assertSame('user-1', json_decode($confirmed->capacityVerdict, true)['confirmedBy']);
    }

    public function testADraftAboveTheCeilingIsRefused()
    {
        $this->expectException(CapacityRefused::class);
        $this->expectExceptionCode(422);

        $this->behavior(new WorkflowPublication([], 'new', [], null), 'exceeds')
            ->notify('beforeValidationOnCreate', $this->model(['workflowId' => 'wf-1', 'confirmLoad' => true]));
    }

    public function testAFailingEstimatorStillPublishesWithVerdictUnknown()
    {
        $model = $this->model(['workflowId' => 'wf-1']);

        $this->assertTrue($this->behavior(new WorkflowPublication([], 'new', [], null), new \RuntimeException('boom'))
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['verdict' => 'unknown', 'error' => 'The capacity estimate failed.', 'confirmedBy' => null], json_decode($model->capacityVerdict, true));
    }

    public function testARefusedDraftIsNotEstimated()
    {
        $model = $this->model(['workflowId' => 'wf-1']);

        $this->assertFalse($this->behavior(new WorkflowPublication([], 'same', [], $this->latest(3)), 'exceeds')
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame(0, $this->estimates);
    }

    /**
     * @dataProvider badWorkflows
     */
    public function testTheWorkflowMustExistAndBelongToAProject($workflowId, $message)
    {
        $model = $this->model(['workflowId' => $workflowId]);

        $this->assertFalse($this->behavior(new WorkflowPublication([], 'new', [], null))
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame([$message], $model->messages);
    }

    public static function badWorkflows()
    {
        return [
            'missing' => ['', 'workflowId must be an existing workflow.'],
            'unknown' => ['gone', 'workflowId must be an existing workflow.'],
            'no project' => ['unscoped', 'An active workflow must belong to at least one project.'],
        ];
    }

    public function testAVersionCannotBeChanged()
    {
        $model = $this->model(['id' => 'v-1', 'workflowId' => 'wf-1']);

        $this->assertFalse($this->behavior(new WorkflowPublication([], 'new', [], null))
            ->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['A workflow version cannot be changed.'], $model->messages);
    }

    /**
     * @param  int $number
     * @return array
     */
    private function latest(int $number)
    {
        return ['id' => 'v-latest', 'number' => $number, 'graphHash' => 'same'];
    }

    /**
     * @param  WorkflowPublication $plan     What the publisher plans
     * @param  string|\Throwable   $capacity The estimate's verdict, or what the estimator throws
     * @return workflowversionBehavior
     */
    private function behavior(WorkflowPublication $plan, $capacity = 'fits')
    {
        $publisher = new class ($plan) extends WorkflowPublisher {
            private $planned;

            public function __construct(WorkflowPublication $plan)
            {
                parent::__construct();
                $this->planned = $plan;
            }

            public function plan(string $workflowId): WorkflowPublication
            {
                return $this->planned;
            }
        };

        return new class ($publisher, $this->capacityCheck($capacity)) extends workflowversionBehavior {
            private $publisher;
            private $check;

            public function __construct(WorkflowPublisher $publisher, PublishCapacityCheck $check)
            {
                $this->publisher = $publisher;
                $this->check = $check;
            }

            protected function capacity(): PublishCapacityCheck
            {
                return $this->check;
            }

            protected function workflowScope(string $workflowId): ?array
            {
                $scopes = ['wf-1' => ['project-1'], 'unscoped' => []];
                return $scopes[$workflowId] ?? null;
            }

            protected function publisher(): WorkflowPublisher
            {
                return $this->publisher;
            }

            protected function currentUserId(): ?string
            {
                return 'user-1';
            }
        };
    }
}
