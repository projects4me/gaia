<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\MVC\Models\Behaviors\integrationoptionlistBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Tests integrationoptionlistBehavior (Integrations D-026) with the lookups replaced, so no database is read.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationoptionlistBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    private function behavior(bool $admin = true, bool $exists = true, ?string $problem = null): integrationoptionlistBehavior
    {
        return new class ($admin, $exists, $problem) extends integrationoptionlistBehavior {
            private bool $admin;
            private bool $exists;
            private ?string $problem;

            public function __construct(bool $admin, bool $exists, ?string $problem)
            {
                $this->admin = $admin;
                $this->exists = $exists;
                $this->problem = $problem;
            }

            protected function authorize()
            {
                if (!$this->admin) {
                    throw new \Gaia\Exception\Access(self::NOT_ALLOWED);
                }
            }

            protected function findConnection($connectionId)
            {
                return $this->exists ? (object) ['connectorKey' => 'fake', 'connectorVersion' => '1'] : null;
            }

            protected function problem($connection, $operation, $field, $context)
            {
                return $this->problem;
            }
        };
    }

    public function testACreateIsStoredPendingWithNoResult()
    {
        $model = $this->model([
            'connectionId' => ' c1 ', 'operation' => 'file_item', 'field' => 'type', 'context' => ['project' => 'p-1'],
            'status' => 'done', 'options' => '[forged]', 'error' => 'forged', 'truncated' => 1,
        ]);

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('c1', $model->connectionId);
        $this->assertSame('pending', $model->status);
        $this->assertSame('{"project":"p-1"}', $model->context);
        $this->assertNull($model->options);
        $this->assertNull($model->error);
        $this->assertSame(0, $model->truncated);
    }

    public function testAMissingContextIsAnEmptyObject()
    {
        $model = $this->model(['connectionId' => 'c1', 'operation' => 'file_item', 'field' => 'project']);

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('{}', $model->context);
    }

    public function testANonAdminIsDenied()
    {
        $this->expectException(\Gaia\Exception\Access::class);
        $this->behavior(false)->notify('beforeValidationOnCreate', $this->model(['connectionId' => 'c1']));
    }

    public function testAMissingConnectionOrNameIsRefused()
    {
        $model = $this->model(['connectionId' => '', 'operation' => 'o', 'field' => 'f']);
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertStringContainsString('existing integration connection', $model->messages[0]);

        $model = $this->model(['connectionId' => 'gone', 'operation' => 'o', 'field' => 'f']);
        $this->assertFalse($this->behavior(true, false)->notify('beforeValidationOnCreate', $model));

        $model = $this->model(['connectionId' => 'c1', 'operation' => '', 'field' => 'f']);
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertStringContainsString('required', $model->messages[0]);
    }

    public function testARequestTheConnectorDoesNotAcceptIsRefusedWithItsProblem()
    {
        $model = $this->model(['connectionId' => 'c1', 'operation' => 'o', 'field' => 'f', 'context' => '{"x":1}']);

        $this->assertFalse($this->behavior(true, true, 'context holds fields the choices do not depend on: x.')->notify('beforeValidationOnCreate', $model));
        $this->assertStringContainsString('do not depend on', $model->messages[0]);
    }

    public function testAnOptionListIsNeverChanged()
    {
        $model = $this->model(['status' => 'done']);

        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertStringContainsString('cannot be changed', $model->messages[0]);
    }
}
