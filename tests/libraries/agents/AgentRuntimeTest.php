<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents;

use Gaia\Libraries\Agents\AgentRuntime;
use Gaia\Libraries\Workspaces\WorkspaceRuntime;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AgentRuntime: an agent binds to an active runtime or ares
 * service client, which then serves it in place of its workspace's runtime
 * (RBAC D-080).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentRuntimeTest extends TestCase
{
    /**
     * An active runtime or ares client may be bound, and no binding is always allowed.
     *
     * @return void
     */
    public function testAnActiveRuntimeOrAresOrNoBindingIsAllowed()
    {
        $rule = $this->rule(['rt1' => ['runtime', 'active'], 'ares1' => ['ares', 'active']], []);

        $this->assertNull($rule->bindingError('rt1'));
        $this->assertNull($rule->bindingError('ares1'));
        $this->assertNull($rule->bindingError(null));
        $this->assertNull($rule->bindingError(''));
    }

    /**
     * Another kind, a disabled client or an unknown id cannot be bound.
     *
     * @return void
     */
    public function testOnlyAnActiveRuntimeOrAresMayBeBound()
    {
        $rule = $this->rule([
            'hermes1' => ['hermes', 'active'],
            'mn1' => ['mnemosyne', 'active'],
            'ares-off' => ['ares', 'disabled'],
        ], []);

        $this->assertSame(AgentRuntime::NOT_A_RUNTIME, $rule->bindingError('hermes1'));
        $this->assertSame(AgentRuntime::NOT_A_RUNTIME, $rule->bindingError('mn1'));
        $this->assertSame(AgentRuntime::NOT_A_RUNTIME, $rule->bindingError('ares-off'));
        $this->assertSame(AgentRuntime::NOT_A_RUNTIME, $rule->bindingError('unknown'));
    }

    /**
     * Only a different value counts as a change.
     *
     * @return void
     */
    public function testIsChange()
    {
        $rule = $this->rule([], []);

        $this->assertFalse($rule->isChange(null, ''));
        $this->assertTrue($rule->isChange(null, 'ares1'));
        $this->assertFalse($rule->isChange(['runtimeId' => 'ares1'], 'ares1'));
        $this->assertTrue($rule->isChange(['runtimeId' => 'ares1'], null));
    }

    /**
     * An agent's own binding serves it alone, overriding its workspace's runtime.
     *
     * @return void
     */
    public function testTheOwnBindingOverridesTheWorkspaceRuntime()
    {
        $rule = $this->rule([], ['w1' => 'rt1']);
        $agent = (object) ['runtimeId' => 'ares1', 'workspaceId' => 'w1'];

        $this->assertTrue($rule->serves('ares1', $agent));
        $this->assertFalse($rule->serves('rt1', $agent));
        $this->assertFalse($rule->serves('', $agent));
    }

    /**
     * Without its own binding an agent is served by its workspace's runtime.
     *
     * @return void
     */
    public function testWithoutAnOwnBindingTheWorkspaceRuntimeServes()
    {
        $rule = $this->rule([], ['w1' => 'rt1', 'w2' => null]);

        $this->assertTrue($rule->serves('rt1', (object) ['runtimeId' => null, 'workspaceId' => 'w1']));
        $this->assertTrue($rule->serves('rt1', (object) ['runtimeId' => '', 'workspaceId' => 'w1']));
        $this->assertFalse($rule->serves('ares1', (object) ['runtimeId' => null, 'workspaceId' => 'w1']));
        $this->assertFalse($rule->serves('rt1', (object) ['runtimeId' => null, 'workspaceId' => 'w2']));
        $this->assertFalse($rule->serves('rt1', (object) ['runtimeId' => null, 'workspaceId' => null]));
    }

    /**
     * A rule reading the given service clients and workspaces.
     *
     * @param  array $clients    id => [kind, status]
     * @param  array $workspaces id => runtimeId
     * @return AgentRuntime
     */
    private function rule(array $clients, array $workspaces)
    {
        $workspaceRule = new class ($workspaces) extends WorkspaceRuntime {
            private $workspaces;

            public function __construct(array $workspaces)
            {
                $this->workspaces = $workspaces;
            }

            protected function findWorkspace($id)
            {
                if (!array_key_exists($id, $this->workspaces)) {
                    return null;
                }

                return (object) ['runtimeId' => $this->workspaces[$id]];
            }
        };

        return new class ($clients, $workspaceRule) extends AgentRuntime {
            private $clients;

            public function __construct(array $clients, WorkspaceRuntime $workspaceRule)
            {
                parent::__construct($workspaceRule);
                $this->clients = $clients;
            }

            protected function findServiceClient($id)
            {
                if (!isset($this->clients[$id])) {
                    return null;
                }

                return (object) ['kind' => $this->clients[$id][0], 'status' => $this->clients[$id][1]];
            }
        };
    }
}
