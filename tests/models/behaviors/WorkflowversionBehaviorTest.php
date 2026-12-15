<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Transform\TransformCatalog;
use Gaia\Libraries\Workflows\WorkflowPublication;
use Gaia\Libraries\Workflows\WorkflowPublisher;
use Gaia\MVC\Models\Behaviors\workflowversionBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for workflowversionBehavior: a version is published for an existing workflow with a project, from a
 * draft that runs and differs from the latest version, and is never changed.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowversionBehaviorTest extends TestCase
{
    use WorkflowModelStub;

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
        $model = $this->model(['workflowId' => 'wf-1']);
        $model->publication = new WorkflowPublication([], 'carried', [], null, 6);

        $this->assertTrue($this->behavior(new WorkflowPublication([], 'same', [], $this->latest(3)))
            ->notify('beforeValidationOnCreate', $model));
        $this->assertSame(7, $model->number);
        $this->assertSame('carried', $model->graphHash);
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
     * @param  WorkflowPublication $plan What the publisher plans
     * @return workflowversionBehavior
     */
    private function behavior(WorkflowPublication $plan)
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

        return new class ($publisher) extends workflowversionBehavior {
            private $publisher;

            public function __construct(WorkflowPublisher $publisher)
            {
                $this->publisher = $publisher;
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
