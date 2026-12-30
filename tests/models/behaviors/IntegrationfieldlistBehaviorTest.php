<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\MVC\Models\Behaviors\integrationfieldlistBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Tests integrationfieldlistBehavior (Integrations D-029) with the lookups replaced, so no database is read.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IntegrationfieldlistBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    private function behavior(bool $admin = true, bool $exists = true, ?string $problem = null): integrationfieldlistBehavior
    {
        return new class ($admin, $exists, $problem) extends integrationfieldlistBehavior {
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

            protected function problem($connection, $eventType)
            {
                return $this->problem;
            }
        };
    }

    public function testACreateIsStoredPendingWithNoResult()
    {
        $model = $this->model([
            'connectionId' => ' c1 ', 'eventType' => ' item.created ',
            'status' => 'done', 'fields' => '[forged]', 'error' => 'forged', 'truncated' => 1,
        ]);

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('c1', $model->connectionId);
        $this->assertSame('item.created', $model->eventType);
        $this->assertSame('pending', $model->status);
        $this->assertNull($model->fields);
        $this->assertNull($model->error);
        $this->assertSame(0, $model->truncated);
    }

    public function testANonAdminIsDenied()
    {
        $this->expectException(\Gaia\Exception\Access::class);
        $this->behavior(false)->notify('beforeValidationOnCreate', $this->model(['connectionId' => 'c1']));
    }

    public function testAMissingConnectionOrEventTypeIsRefused()
    {
        $model = $this->model(['connectionId' => '', 'eventType' => 'item.created']);
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertStringContainsString('existing integration connection', $model->messages[0]);

        $model = $this->model(['connectionId' => 'gone', 'eventType' => 'item.created']);
        $this->assertFalse($this->behavior(true, false)->notify('beforeValidationOnCreate', $model));

        $model = $this->model(['connectionId' => 'c1', 'eventType' => '']);
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertStringContainsString('eventType is required', $model->messages[0]);
    }

    public function testARequestTheConnectorDoesNotAcceptIsRefusedWithItsProblem()
    {
        $model = $this->model(['connectionId' => 'c1', 'eventType' => 'item.created']);

        $this->assertFalse($this->behavior(true, true, 'The connector of this connection does not list custom fields.')->notify('beforeValidationOnCreate', $model));
        $this->assertStringContainsString('does not list custom fields', $model->messages[0]);
    }

    public function testAFieldListIsNeverChanged()
    {
        $model = $this->model(['status' => 'done']);

        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertStringContainsString('cannot be changed', $model->messages[0]);
    }
}
