<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Limits\LimitCatalog;
use Gaia\Libraries\Limits\LimitDefinition;
use Gaia\Libraries\Limits\LimitOverrideValidator;
use Gaia\MVC\Models\Behaviors\limitsBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for limitsBehavior (Limits D-002): the override is validated for the model's layer (422), stored
 * normalised, and setting or changing it needs `workspace.update` (403).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LimitsBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    /**
     * @param bool   $mayChange Whether the caller has workspace.update
     * @param string $layer
     * @return limitsBehavior
     */
    private function behavior(bool $mayChange, string $layer = LimitDefinition::LAYER_WORKFLOW)
    {
        $validator = new LimitOverrideValidator(LimitCatalog::fromConfig([]));

        return new class ($validator, $mayChange, $layer) extends limitsBehavior {
            private $mayChange;
            private $layer;

            public function __construct($validator, $mayChange, $layer)
            {
                parent::__construct($validator);
                $this->mayChange = $mayChange;
                $this->layer = $layer;
            }

            protected function mayChange()
            {
                return $this->mayChange;
            }

            protected function layerOf($model)
            {
                return $this->layer;
            }
        };
    }

    public function testEachModelHasALayer(): void
    {
        $this->assertSame(LimitDefinition::LAYER_CONNECTION, limitsBehavior::LAYERS['Integrationconnection']);
        $this->assertSame(LimitDefinition::LAYER_WORKFLOW, limitsBehavior::LAYERS['Workflow']);
        $this->assertSame(LimitDefinition::LAYER_WORKSPACE, limitsBehavior::LAYERS['Workspace']);
    }

    public function testCreateWithoutLimitsPassesForAnyone(): void
    {
        $model = $this->model(['name' => 'Triage']);

        $this->assertTrue($this->behavior(false)->notify('beforeValidationOnCreate', $model));
        $this->assertNull($model->limits);
    }

    public function testAWorkspaceAdminSetsAValidOverrideStoredSorted(): void
    {
        $model = $this->model(['limits' => ['workflow.runsPerHour' => 50, 'chain.maxDepth' => 2]]);

        $this->assertTrue($this->behavior(true)->notify('beforeValidationOnCreate', $model));
        $this->assertSame('{"chain.maxDepth":2,"workflow.runsPerHour":50}', $model->limits);
    }

    public function testAnInvalidOverrideIsRefusedWithTheKeyNamed(): void
    {
        $model = $this->model(['limits' => '{"connection.concurrency": 1}'], ['limits' => null]);

        $this->assertFalse($this->behavior(true)->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['limits: connection.concurrency cannot be set on a workflow.'], $model->messages);
    }

    public function testChangingTheOverrideNeedsWorkspaceUpdate(): void
    {
        $this->expectException(Access::class);
        $this->expectExceptionMessage(limitsBehavior::NOT_ALLOWED);

        $model = $this->model(['limits' => '{"workflow.runsPerHour": 60}'], ['limits' => '{"workflow.runsPerHour":50}']);
        $this->behavior(false)->notify('beforeValidationOnUpdate', $model);
    }

    public function testClearingTheOverrideNeedsWorkspaceUpdate(): void
    {
        $this->expectException(Access::class);

        $model = $this->model(['limits' => null], ['limits' => '{"workflow.runsPerHour":50}']);
        $this->behavior(false)->notify('beforeValidationOnUpdate', $model);
    }

    public function testOtherFieldsSaveWhenTheOverrideIsUnchanged(): void
    {
        $model = $this->model(
            ['name' => 'Renamed', 'limits' => '{ "workflow.runsPerHour": 50 }'],
            ['name' => 'Triage', 'limits' => '{"workflow.runsPerHour":50}']
        );

        $this->assertTrue($this->behavior(false)->notify('beforeValidationOnUpdate', $model));
        $this->assertSame('{"workflow.runsPerHour":50}', $model->limits);
    }

    public function testAnUnchangedOverrideTheCatalogNoLongerAllowsDoesNotBlockOtherFields(): void
    {
        $model = $this->model(
            ['name' => 'Renamed', 'limits' => '{"connection.concurrency":1}'],
            ['name' => 'Triage', 'limits' => '{"connection.concurrency":1}']
        );

        $this->assertTrue($this->behavior(false)->notify('beforeValidationOnUpdate', $model));
        $this->assertSame([], $model->messages);
    }

    public function testAnEqualNumberWrittenAsAFloatIsAChange(): void
    {
        $this->expectException(Access::class);

        $model = $this->model(['limits' => '{"workflow.runsPerHour": 50.0}'], ['limits' => '{"workflow.runsPerHour":50}']);
        $this->behavior(false)->notify('beforeValidationOnUpdate', $model);
    }

    public function testAWorkspaceAdminClearsTheOverrideToNull(): void
    {
        $model = $this->model(['limits' => '{}'], ['limits' => '{"workflow.runsPerHour":50}']);

        $this->assertTrue($this->behavior(true)->notify('beforeValidationOnUpdate', $model));
        $this->assertNull($model->limits);
    }

    public function testASoftDeleteIsNotChecked(): void
    {
        $model = $this->model(['limits' => 'garbage', 'isDeleting' => true], ['limits' => 'garbage']);

        $this->assertTrue($this->behavior(false)->notify('beforeValidationOnUpdate', $model));
    }
}
