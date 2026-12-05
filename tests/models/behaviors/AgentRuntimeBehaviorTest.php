<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Agents\AgentRuntime;
use Gaia\MVC\Models\Behaviors\agentRuntimeBehavior;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AgentWorkspaceFakeModel.php';

/**
 * Unit tests for agentRuntimeBehavior: an agent's own runtimeId is checked
 * against AgentRuntime when it is set or changed (RBAC D-080).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentRuntimeBehaviorTest extends TestCase
{
    /**
     * Binding an agent to a client that is no runtime or ares is refused.
     *
     * @return void
     */
    public function testBindingToAnotherKindIsRefused()
    {
        $model = AgentWorkspaceFakeModel::make(['runtimeId' => 'hermes1'], ['runtimeId' => null]);

        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['runtimeId'], $model->messages);
    }

    /**
     * Binding an agent to an active ares client passes, as does no binding.
     *
     * @return void
     */
    public function testBindingToAresOrNoneIsAllowed()
    {
        $ares = AgentWorkspaceFakeModel::make(['runtimeId' => 'ares1']);
        $none = AgentWorkspaceFakeModel::make(['runtimeId' => null]);

        $this->assertNotFalse($this->behavior()->notify('beforeValidationOnCreate', $ares));
        $this->assertNotFalse($this->behavior()->notify('beforeValidationOnCreate', $none));
        $this->assertSame([], $ares->messages);
    }

    /**
     * The behavior with a rule that knows one active ares and one hermes client.
     *
     * @return agentRuntimeBehavior
     */
    private function behavior()
    {
        return new class extends agentRuntimeBehavior {
            protected function rule()
            {
                return new class extends AgentRuntime {
                    protected function findServiceClient($id)
                    {
                        $clients = ['ares1' => 'ares', 'hermes1' => 'hermes'];

                        return isset($clients[$id]) ? (object) ['kind' => $clients[$id], 'status' => 'active'] : null;
                    }
                };
            }
        };
    }
}
