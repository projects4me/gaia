<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents;

use Gaia\Libraries\Agents\AgentAiCoverage;
use Gaia\Libraries\Agents\CoveringAgents;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AgentAiCoverage: which agents may have AI for all projects
 * on (Docs D-019).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentAiCoverageTest extends TestCase
{
    /**
     * On a create only turning it on is a change; on an update any flip is.
     *
     * @return void
     */
    public function testIsChange()
    {
        $rule = $this->rule();

        $this->assertTrue($rule->isChange(null, true));
        $this->assertTrue($rule->isChange(null, '1'));
        $this->assertFalse($rule->isChange(null, false));
        $this->assertFalse($rule->isChange(null, null));
        $this->assertTrue($rule->isChange(['aiAllProjects' => false], 'true'));
        $this->assertTrue($rule->isChange(['aiAllProjects' => true], 0));
        $this->assertFalse($rule->isChange(['aiAllProjects' => 't'], true));
        $this->assertFalse($rule->isChange(['aiAllProjects' => null], '0'));
    }

    /**
     * A live, delegable agent alone in its workspace may have it on, invited or active.
     *
     * @return void
     */
    public function testALiveDelegableAgentAloneInItsWorkspaceMayHaveItOn()
    {
        $this->assertNull($this->rule()->error($this->agent()));
        $this->assertNull($this->rule(['user' => (object) ['accountStatus' => 'Invited']])->error($this->agent()));
    }

    /**
     * An agent whose user is missing or not active or invited is refused.
     *
     * @return void
     */
    public function testAnAgentThatIsNotLiveIsRefused()
    {
        $this->assertSame(AgentAiCoverage::NOT_LIVE, $this->rule(['user' => null])->error($this->agent()));
        $this->assertSame(
            AgentAiCoverage::NOT_LIVE,
            $this->rule(['user' => (object) ['accountStatus' => 'disabled']])->error($this->agent())
        );
    }

    /**
     * An agent without delegation scopes is refused.
     *
     * @return void
     */
    public function testAnAgentThatIsNotDelegableIsRefused()
    {
        foreach ([null, '', '[]'] as $scopes) {
            $this->assertSame(
                AgentAiCoverage::NOT_DELEGABLE,
                $this->rule()->error($this->agent(['delegationScopes' => $scopes]))
            );
        }
    }

    /**
     * A second agent of the workspace is refused, after the workspace row is locked.
     *
     * @return void
     */
    public function testASecondAgentOfTheWorkspaceIsRefused()
    {
        $rule = $this->rule(['covering' => 'agent-2']);

        $this->assertSame(AgentAiCoverage::TAKEN, $rule->error($this->agent()));
        $this->assertSame(['ws-1'], $rule->locked);
    }

    /**
     * The agent that already covers its workspace may stay on.
     *
     * @return void
     */
    public function testTheCoveringAgentItselfMayStayOn()
    {
        $this->assertNull($this->rule(['covering' => 'agent-1'])->error($this->agent()));
    }

    /**
     * @param  array $attributes
     * @return object
     */
    private function agent(array $attributes = [])
    {
        return (object) ($attributes + [
            'id' => 'agent-1',
            'userId' => 'user-1',
            'workspaceId' => 'ws-1',
            'delegationScopes' => '["doc.get"]',
        ]);
    }

    /**
     * @param  array $state user (the agent's user), covering (the workspace's covering agent id)
     * @return AgentAiCoverage
     */
    private function rule(array $state = [])
    {
        $state += ['user' => (object) ['accountStatus' => 'active'], 'covering' => null];

        $agents = new class ($state['covering']) extends CoveringAgents {
            private $covering;

            public function __construct($covering)
            {
                $this->covering = $covering;
            }

            public function of($workspaceId)
            {
                return $this->covering;
            }
        };

        return new class ($agents, $state) extends AgentAiCoverage {
            public $locked = [];
            private $state;

            public function __construct($agents, array $state)
            {
                parent::__construct($agents);
                $this->state = $state;
            }

            protected function findUser($userId)
            {
                return $this->state['user'];
            }

            protected function lockWorkspace($workspaceId)
            {
                $this->locked[] = $workspaceId;
            }
        };
    }
}
