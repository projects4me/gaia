<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Exception\CapacityRefused;
use Gaia\Libraries\Capacity\PublishCapacityCheck;
use Gaia\Libraries\Workflows\WorkflowPublication;
use Gaia\Libraries\Workflows\WorkflowPublisher;
use Gaia\Libraries\Workflows\WorkflowSnapshot;
use Gaia\MVC\Models\Behaviors\workflowBehavior;
use Gaia\MVC\Models\Workflowversion;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for workflowBehavior: status, scope and owner checks, and the
 * graph check and publish on activation.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowBehaviorTest extends TestCase
{
    use WorkflowModelStub;
    use CapacityCheckStub;

    public function testCreateStartsAsADraftAtVersionZero()
    {
        $model = $this->model(['name' => 'Triage', 'version' => 7, 'scope' => ['project-1']]);

        $this->assertNotFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('Draft', $model->status);
        $this->assertSame(0, $model->version);
        $this->assertSame('["project-1"]', $model->scope);
    }

    /**
     * A new workflow opts in to triggers from workflows (Workflows D-003); the column default keeps older ones on.
     */
    public function testCreateRefusesTriggersFromWorkflowsUnlessSent()
    {
        $model = $this->model(['name' => 'Triage', 'scope' => ['project-1']]);
        $this->assertNotFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertFalse($model->allowWorkflowTriggers);
        $this->assertSame(0, $model->selfTriggerLimit);

        $sent = $this->model(['name' => 'Cascade', 'allowWorkflowTriggers' => 'true', 'selfTriggerLimit' => '2']);
        $this->assertNotFalse($this->behavior()->notify('beforeValidationOnCreate', $sent));
        $this->assertTrue($sent->allowWorkflowTriggers);
        $this->assertSame(2, $sent->selfTriggerLimit);
    }

    public function testAnUpdateMayChangeTheCascadeSettings()
    {
        $model = $this->model(
            ['id' => 'wf-1', 'name' => 'Triage', 'status' => 'Draft', 'version' => 0, 'allowWorkflowTriggers' => 0, 'selfTriggerLimit' => 3],
            ['status' => 'Draft', 'version' => 0]
        );

        $this->assertNotFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertFalse($model->allowWorkflowTriggers);
        $this->assertSame(3, $model->selfTriggerLimit);
    }

    public function testCreateCannotStartActive()
    {
        $model = $this->model(['name' => 'Triage', 'status' => 'Active', 'scope' => ['project-1']]);

        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['Add a trigger and its steps before activating a workflow.'], $model->messages);
    }

    /**
     * @dataProvider invalidFields
     */
    public function testRejectsInvalidFields(array $values, $message)
    {
        $model = $this->model(array_merge(['name' => 'Triage', 'status' => 'Draft'], $values));

        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame([$message], $model->messages);
    }

    public static function invalidFields()
    {
        return [
            'status' => [['status' => 'Paused'], 'status must be one of Draft, Active, Disabled.'],
            'scope not a list' => [['scope' => '{"a":1}'], 'scope must be a JSON list of project ids.'],
            'scope project missing' => [['scope' => '["gone"]'], 'scope must list existing projects.'],
            'owner missing' => [['ownerId' => 'gone'], 'ownerId must be an existing user.'],
            'allowWorkflowTriggers not a boolean' => [
                ['allowWorkflowTriggers' => 'maybe'], 'allowWorkflowTriggers must be true or false.',
            ],
            'selfTriggerLimit negative' => [
                ['selfTriggerLimit' => -1], 'selfTriggerLimit must be a whole number of 0 or more.',
            ],
            'selfTriggerLimit not a number' => [
                ['selfTriggerLimit' => 'twice'], 'selfTriggerLimit must be a whole number of 0 or more.',
            ],
            'allowWorkflowTriggers a list' => [
                ['allowWorkflowTriggers' => [true]], 'allowWorkflowTriggers must be true or false.',
            ],
            'allowWorkflowTriggers yes' => [
                ['allowWorkflowTriggers' => 'yes'], 'allowWorkflowTriggers must be true or false.',
            ],
            'selfTriggerLimit a list' => [
                ['selfTriggerLimit' => [1]], 'selfTriggerLimit must be a whole number of 0 or more.',
            ],
            'selfTriggerLimit above the column' => [
                ['selfTriggerLimit' => '99999999999'], 'selfTriggerLimit must be a whole number of 0 or more.',
            ],
        ];
    }

    public function testAnActiveWorkflowBelongsToAProject()
    {
        $model = $this->model(['id' => 'wf-1', 'name' => 'Triage', 'status' => 'Active', 'version' => 0, 'scope' => []],
            ['status' => 'Draft', 'version' => 0]);

        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['An active workflow must belong to at least one project.'], $model->messages);

        $draft = $this->model(['id' => 'wf-2', 'name' => 'Sketch', 'status' => 'Draft', 'version' => 0],
            ['status' => 'Draft', 'version' => 0]);
        $this->assertNotFalse($this->behavior()->notify('beforeValidationOnUpdate', $draft));
    }

    public function testActivatingChecksTheGraph()
    {
        $model = $this->model(['id' => 'wf-1', 'name' => 'Triage', 'status' => 'Active', 'version' => 0,
            'scope' => ['project-1']], ['status' => 'Draft', 'version' => 0]);

        $this->assertFalse($this->behavior([], [])->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['A workflow needs exactly one trigger; it has 0.'], $model->messages);
    }

    public function testActivatingAValidGraphPublishesTheNextVersion()
    {
        $model = $this->model(['id' => 'wf-1', 'name' => 'Triage', 'status' => 'Active', 'version' => 99,
            'scope' => ['project-1']], ['status' => 'Disabled', 'version' => 2]);
        $behavior = $this->behavior();

        $this->assertNotFalse($behavior->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(3, $model->version);
        $this->assertSame([], $behavior->recorded);

        $behavior->notify('afterUpdate', $model);
        $this->assertSame([['wf-1', 3, ['verdict' => 'fits', 'advice' => [], 'confirmedBy' => null]]], $behavior->recorded);
        $behavior->notify('afterUpdate', $model);
        $this->assertCount(1, $behavior->recorded);
    }

    public function testActivatingNearTheLimitIsRefusedUntilConfirmed()
    {
        $values = ['id' => 'wf-1', 'name' => 'Triage', 'status' => 'Active', 'version' => 0, 'scope' => ['project-1']];
        $model = $this->model($values, ['status' => 'Draft', 'version' => 0]);
        try {
            $this->behavior(null, [], null, 'near')->notify('beforeValidationOnUpdate', $model);
            $this->fail('A load near the limit was activated without a confirmation.');
        } catch (CapacityRefused $refusal) {
            $this->assertSame(409, $refusal->getCode());
        }

        $confirmed = $this->model($values + ['confirmLoad' => true], ['status' => 'Draft', 'version' => 0]);
        $behavior = $this->behavior(null, [], null, 'near');
        $this->assertNotFalse($behavior->notify('beforeValidationOnUpdate', $confirmed));
        $behavior->notify('afterUpdate', $confirmed);
        $this->assertSame('user-1', $behavior->recorded[0][2]['confirmedBy']);
    }

    public function testActivatingAboveTheCeilingIsRefused()
    {
        $model = $this->model(['id' => 'wf-1', 'name' => 'Triage', 'status' => 'Active', 'version' => 0,
            'scope' => ['project-1'], 'confirmLoad' => true], ['status' => 'Draft', 'version' => 0]);

        $this->expectException(CapacityRefused::class);
        $this->expectExceptionCode(422);
        $this->behavior(null, [], null, 'exceeds')->notify('beforeValidationOnUpdate', $model);
    }

    public function testActivatingWithAFailingEstimatorStillPublishes()
    {
        $model = $this->model(['id' => 'wf-1', 'name' => 'Triage', 'status' => 'Active', 'version' => 0,
            'scope' => ['project-1']], ['status' => 'Draft', 'version' => 0]);
        $behavior = $this->behavior(null, [], null, new \RuntimeException('boom'));

        $this->assertNotFalse($behavior->notify('beforeValidationOnUpdate', $model));
        $behavior->notify('afterUpdate', $model);
        $this->assertSame('unknown', $behavior->recorded[0][2]['verdict']);
    }

    public function testReactivatingAnUnchangedGraphChecksTheLoadToo()
    {
        $model = $this->model(['id' => 'wf-1', 'name' => 'Triage', 'status' => 'Active', 'version' => 99,
            'scope' => ['project-1']], ['status' => 'Disabled', 'version' => 4]);

        $this->expectException(CapacityRefused::class);
        $this->behavior(null, [], ['number' => 4, 'graphHash' => 'same'], 'exceeds')
            ->notify('beforeValidationOnUpdate', $model);
    }

    public function testReactivatingAnUnchangedGraphActivatesTheLatestVersion()
    {
        $model = $this->model(['id' => 'wf-1', 'name' => 'Triage', 'status' => 'Active', 'version' => 99,
            'scope' => ['project-1']], ['status' => 'Disabled', 'version' => 4]);
        $behavior = $this->behavior(null, [], ['number' => 4, 'graphHash' => 'same']);

        $this->assertNotFalse($behavior->notify('beforeValidationOnUpdate', $model));
        $behavior->notify('afterUpdate', $model);

        $this->assertSame(4, $model->version);
        $this->assertSame([], $behavior->recorded);
    }

    public function testOtherUpdatesKeepTheVersion()
    {
        $model = $this->model(['id' => 'wf-1', 'name' => 'Renamed', 'status' => 'Active', 'version' => 99,
            'scope' => '["project-1"]'], ['status' => 'Active', 'version' => 2]);

        $this->assertNotFalse($this->behavior([], [])->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(2, $model->version);
    }

    public function testAnActiveWorkflowFollowsItsLatestVersion()
    {
        $model = $this->model(['id' => 'wf-1', 'name' => 'Triage', 'status' => 'Active', 'version' => 99,
            'scope' => '["project-1"]'], ['status' => 'Active', 'version' => 2]);

        $this->assertNotFalse($this->behavior(null, [], ['number' => 5, 'graphHash' => 'x'])
            ->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(5, $model->version);
    }

    /**
     * @param  array|null $nodes  the graph; null for a valid one
     * @param  array      $edges
     * @param  array|null $latest the latest version (number, graphHash 'same' for the given graph); none when null
     * @param  string|\Throwable $capacity the estimate's verdict, or what the estimator throws
     * @return workflowBehavior
     */
    private function behavior(?array $nodes = null, array $edges = [], ?array $latest = null, $capacity = 'fits')
    {
        if ($nodes === null) {
            $nodes = [
                ['id' => 't', 'name' => 't', 'category' => 'trigger', 'kind' => 'issue.created', 'config' => []],
                ['id' => 'end', 'name' => 'end', 'category' => 'action', 'kind' => 'end', 'config' => []],
            ];
            $edges = [['id' => 'e', 'fromNodeId' => 't', 'fromPort' => 'next', 'toNodeId' => 'end']];
        }

        return new class ($nodes, $edges, $latest, $this->capacityCheck($capacity)) extends workflowBehavior {
            public $recorded = [];
            private $publisher;
            private $check;

            public function __construct(array $nodes, array $edges, ?array $latest, PublishCapacityCheck $check)
            {
                $this->check = $check;
                $this->publisher = new class ($nodes, $edges, $latest, $this) extends WorkflowPublisher {
                    private $nodes;
                    private $edges;
                    private $latestRow;
                    private $behavior;

                    public function __construct(array $nodes, array $edges, ?array $latest, $behavior)
                    {
                        parent::__construct();
                        $this->nodes = $nodes;
                        $this->edges = $edges;
                        $this->behavior = $behavior;
                        if ($latest !== null && $latest['graphHash'] === 'same') {
                            $snapshots = new WorkflowSnapshot();
                            $latest['graphHash'] = $snapshots->hash($snapshots->build($nodes, $edges));
                        }
                        $this->latestRow = $latest === null ? null : $latest + ['id' => 'v-latest'];
                    }

                    public function record(string $workflowId, WorkflowPublication $plan, ?array $capacity = null): Workflowversion
                    {
                        $this->behavior->recorded[] = [$workflowId, $plan->number(), $capacity];
                        return (new \ReflectionClass(Workflowversion::class))->newInstanceWithoutConstructor();
                    }

                    protected function lock(string $workflowId): void
                    {
                    }

                    protected function draft(string $workflowId): array
                    {
                        return [$this->nodes, $this->edges];
                    }

                    protected function latest(string $workflowId): ?array
                    {
                        return $this->latestRow;
                    }

                    protected function currentVersion(string $workflowId): int
                    {
                        return 2;
                    }
                };
            }

            protected function publisher()
            {
                return $this->publisher;
            }

            protected function capacity()
            {
                return $this->check;
            }

            protected function currentUserId()
            {
                return 'user-1';
            }

            protected function exists($model, $id)
            {
                return $id !== 'gone';
            }
        };
    }
}
