<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Agents\Blocks\AgentBlockReferences;
use Gaia\Libraries\Agents\RuntimeAgents;
use Gaia\MVC\Models\Behaviors\agenteventBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Tests agenteventBehavior (Agent runtime D-001): a runtime posts only hand-offs, for an agent it serves, on a live
 * issue and, when it names one, a block of that issue; events are never changed.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgenteventBehaviorTest extends TestCase
{
    use WorkflowModelStub;

    public function testAHandOffIsCompletedFromTheIssue()
    {
        $model = $this->model($this->event(['blockId' => '', 'note' => ' to a person ']));

        $this->assertTrue($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame('project-1', $model->projectId);
        $this->assertNull($model->blockId);
        $this->assertSame('to a person', $model->note);
        $this->assertNotEmpty($model->at);
    }

    public function testARuntimePostsOnlyHandOffs()
    {
        $model = $this->model($this->event(['kind' => 'resolved']));

        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['kind must be handed_off; the other kinds follow an agent block.'], $model->messages);
    }

    public function testAnEventNeedsARuntimeThatServesTheAgent()
    {
        $model = $this->model($this->event(['serviceClientId' => null]));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['Only a runtime posts an agent event.'], $model->messages);

        $model = $this->model($this->event(['agentId' => 'agent-elsewhere']));
        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['agentId must be an agent this runtime serves.'], $model->messages);
    }

    public function testTheBlockMustBeOnTheSameIssue()
    {
        $model = $this->model($this->event(['blockId' => 'block-of-another-issue']));

        $this->assertFalse($this->behavior()->notify('beforeValidationOnCreate', $model));
        $this->assertSame(['blockId must be an agent block of the issue.'], $model->messages);
    }

    public function testAnEventCannotBeChanged()
    {
        $model = $this->model($this->event());

        $this->assertFalse($this->behavior()->notify('beforeValidationOnUpdate', $model));
        $this->assertSame(['An agent event cannot be changed.'], $model->messages);
    }

    /**
     * @param  array $overrides
     * @return array
     */
    private function event(array $overrides = [])
    {
        return array_merge([
            'serviceClientId' => 'runtime-client',
            'agentId' => 'agent-1',
            'issueId' => 'issue-1',
            'blockId' => 'block-1',
            'kind' => 'handed_off',
            'note' => null,
        ], $overrides);
    }

    /**
     * A behaviour with issue-1 (project-1) and its block-1, and agent-1 served by runtime-client.
     *
     * @return agenteventBehavior
     */
    private function behavior()
    {
        return new class extends agenteventBehavior {
            public function __construct()
            {
            }

            protected function references(): AgentBlockReferences
            {
                return new class extends AgentBlockReferences {
                    public function projectOfIssue(string $issueId): ?string
                    {
                        return $issueId === 'issue-1' ? 'project-1' : null;
                    }

                    public function isBlockOfIssue(string $blockId, string $issueId): bool
                    {
                        return $blockId === 'block-1' && $issueId === 'issue-1';
                    }
                };
            }

            protected function runtimeAgents(): RuntimeAgents
            {
                return new class extends RuntimeAgents {
                    public function __construct()
                    {
                    }

                    public function serves(string $oauthClientId, string $agentId): bool
                    {
                        return $oauthClientId === 'runtime-client' && $agentId === 'agent-1';
                    }
                };
            }
        };
    }
}
