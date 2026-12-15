<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\MVC\Models\Behaviors\integrationconnectiontestBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Tests integrationconnectiontestBehavior (Integrations D-004) with the lookups replaced, so no database is read.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationconnectiontestBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    private function behavior(bool $admin = true, bool $exists = true): integrationconnectiontestBehavior
    {
        return new class ($admin, $exists) extends integrationconnectiontestBehavior {
            private bool $admin;
            private bool $exists;

            public function __construct(bool $admin, bool $exists)
            {
                $this->admin = $admin;
                $this->exists = $exists;
            }

            protected function authorize()
            {
                if (!$this->admin) {
                    throw new \Gaia\Exception\Access(self::NOT_ALLOWED);
                }
            }

            protected function connectionExists($connectionId)
            {
                return $this->exists;
            }
        };
    }

    public function testACreateIsStoredQueuedWithNoResult()
    {
        $model = $this->model(['connectionId' => ' c1 ', 'status' => 'passed', 'message' => 'forged']);

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('c1', $model->connectionId);
        $this->assertSame('queued', $model->status);
        $this->assertNull($model->message);
        $this->assertNull($model->finishedAt);
    }

    public function testANonAdminIsDenied()
    {
        $this->expectException(\Gaia\Exception\Access::class);
        $this->behavior(false)->notify('beforeValidationOnCreate', $this->model(['connectionId' => 'c1']));
    }

    public function testAMissingConnectionIsRefused()
    {
        foreach ([['connectionId' => ''], ['connectionId' => 'gone']] as $values) {
            $model = $this->model($values);

            $this->assertFalse($this->behavior(true, $values['connectionId'] === '')->notify('beforeValidationOnCreate', $model));
            $this->assertStringContainsString('existing integration connection', $model->messages[0]);
        }
    }

    public function testATestIsNeverChanged()
    {
        $model = $this->model(['status' => 'passed']);

        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertStringContainsString('cannot be changed', $model->messages[0]);
    }
}
