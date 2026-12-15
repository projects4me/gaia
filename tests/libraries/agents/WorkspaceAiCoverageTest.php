<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Agents;

use Gaia\Libraries\Agents\CoveringAgents;
use Gaia\Libraries\Agents\WorkspaceAiCoverage;
use Gaia\Libraries\Workspaces\WorkspaceMemberships;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeProjectaiRow.php';

/**
 * Unit tests for WorkspaceAiCoverage: the projects' AI settings follow their
 * workspace's AI-for-all-projects agent (Docs D-019).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkspaceAiCoverageTest extends TestCase
{
    /**
     * Turning it on creates the missing rows and takes existing ones over, keeping their limits.
     *
     * @return void
     */
    public function testApplyCoversEveryProjectOfTheWorkspace()
    {
        $existing = $this->row(['projectId' => 'p2', 'enabled' => false, 'agentId' => 'other', 'userRequestsPerHour' => 20]);
        $coverage = $this->coverage(['projects' => ['ws-1' => ['p1', 'p2']], 'rows' => ['p2' => $existing]]);

        $coverage->apply((object) ['id' => 'agent-1', 'workspaceId' => 'ws-1']);

        $this->assertCount(1, $coverage->created);
        $created = $coverage->created[0];
        $this->assertSame(['p1', '1', 'agent-1', 1], [$created->projectId, $created->enabled, $created->agentId, $created->saves]);
        $this->assertNotEmpty($created->id);
        $this->assertSame(['1', 'agent-1', 20, 1], [$existing->enabled, $existing->agentId, $existing->userRequestsPerHour, $existing->saves]);
    }

    /**
     * A row already enabled with the agent is not saved again.
     *
     * @return void
     */
    public function testApplyLeavesACoveredProjectAlone()
    {
        $covered = $this->row(['projectId' => 'p1', 'enabled' => true, 'agentId' => 'agent-1']);
        $coverage = $this->coverage(['projects' => ['ws-1' => ['p1']], 'rows' => ['p1' => $covered]]);

        $coverage->apply((object) ['id' => 'agent-1', 'workspaceId' => 'ws-1']);

        $this->assertSame(0, $covered->saves);
        $this->assertSame([], $coverage->created);
    }

    /**
     * A row the Projectai rules refuse fails the whole switch, with the reason.
     *
     * @return void
     */
    public function testApplyThrowsWhenARowIsRefused()
    {
        $refused = $this->row(['projectId' => 'p1', 'enabled' => false, 'agentId' => null], 'The agent is not live.');
        $coverage = $this->coverage(['projects' => ['ws-1' => ['p1']], 'rows' => ['p1' => $refused]]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not save the AI settings of project p1: The agent is not live.');

        $coverage->apply((object) ['id' => 'agent-1', 'workspaceId' => 'ws-1']);
    }

    /**
     * Turning it off disables the rows the agent acts on and keeps them.
     *
     * @return void
     */
    public function testWithdrawDisablesTheAgentsRows()
    {
        $one = $this->row(['projectId' => 'p1', 'enabled' => true, 'agentId' => 'agent-1']);
        $two = $this->row(['projectId' => 'p2', 'enabled' => true, 'agentId' => 'agent-1']);
        $coverage = $this->coverage(['enabled' => ['agent-1' => [$one, $two]]]);

        $coverage->withdraw('agent-1');

        $this->assertSame(['0', 'agent-1', 1], [$one->enabled, $one->agentId, $one->saves]);
        $this->assertSame(['0', 'agent-1', 1], [$two->enabled, $two->agentId, $two->saves]);
    }

    /**
     * A row that cannot be disabled fails the switch.
     *
     * @return void
     */
    public function testWithdrawThrowsWhenARowIsRefused()
    {
        $refused = $this->row(['projectId' => 'p1', 'enabled' => true, 'agentId' => 'agent-1'], 'nope');
        $coverage = $this->coverage(['enabled' => ['agent-1' => [$refused]]]);

        $this->expectException(\RuntimeException::class);

        $coverage->withdraw('agent-1');
    }

    /**
     * A project joining a workspace with a covering agent is covered.
     *
     * @return void
     */
    public function testAJoiningProjectIsCovered()
    {
        $coverage = $this->coverage(['covering' => ['ws-1' => 'agent-1']]);

        $this->assertNull($coverage->projectJoined('p9', 'ws-1'));
        $this->assertSame(['p9', '1', 'agent-1'], [$coverage->created[0]->projectId, $coverage->created[0]->enabled, $coverage->created[0]->agentId]);
    }

    /**
     * Without a covering agent, or without a project or workspace, nothing is written.
     *
     * @return void
     */
    public function testAJoiningProjectWithoutACoveringAgentIsLeftAlone()
    {
        $coverage = $this->coverage();

        $this->assertNull($coverage->projectJoined('p9', 'ws-1'));
        $this->assertNull($coverage->projectJoined('', 'ws-1'));
        $this->assertNull($coverage->projectJoined('p9', null));
        $this->assertSame([], $coverage->created);
    }

    /**
     * A refused row is reported, not thrown: the project stays created.
     *
     * @return void
     */
    public function testAJoiningProjectThatCannotBeCoveredReportsWhy()
    {
        $refused = $this->row(['projectId' => 'p9', 'enabled' => false, 'agentId' => null], 'The agent is not live.');
        $coverage = $this->coverage(['covering' => ['ws-1' => 'agent-1'], 'rows' => ['p9' => $refused]]);

        $this->assertSame('Could not save the AI settings of project p9: The agent is not live.', $coverage->projectJoined('p9', 'ws-1'));
    }

    /**
     * A moved project leaves its agent from the old workspace and gets the new one's covering agent.
     *
     * @return void
     */
    public function testAMovedProjectChangesAgent()
    {
        $row = $this->row(['projectId' => 'p1', 'enabled' => true, 'agentId' => 'agent-old']);
        $coverage = $this->coverage([
            'covering' => ['ws-new' => 'agent-new'],
            'agents' => ['agent-old' => 'ws-old'],
            'rows' => ['p1' => $row],
        ]);

        $this->assertNull($coverage->projectMoved('p1', 'ws-old', 'ws-new'));

        $this->assertSame(['1', 'agent-new', 2], [$row->enabled, $row->agentId, $row->saves]);
    }

    /**
     * Moved into a workspace without a covering agent, the row of an agent from elsewhere is disabled.
     *
     * @return void
     */
    public function testAMovedProjectLeavesTheOldAgent()
    {
        $row = $this->row(['projectId' => 'p1', 'enabled' => true, 'agentId' => 'agent-old']);
        $coverage = $this->coverage(['agents' => ['agent-old' => 'ws-old'], 'rows' => ['p1' => $row]]);

        $this->assertNull($coverage->projectMoved('p1', 'ws-old', 'ws-new'));

        $this->assertSame(['0', 'agent-old', 1], [$row->enabled, $row->agentId, $row->saves]);
    }

    /**
     * A row whose agent belongs to the new workspace is kept as it is.
     *
     * @return void
     */
    public function testAMovedProjectKeepsARowOfTheNewWorkspace()
    {
        $row = $this->row(['projectId' => 'p1', 'enabled' => true, 'agentId' => 'agent-manual']);
        $coverage = $this->coverage(['agents' => ['agent-manual' => 'ws-new'], 'rows' => ['p1' => $row]]);

        $this->assertNull($coverage->projectMoved('p1', 'ws-old', 'ws-new'));

        $this->assertSame([true, 'agent-manual', 0], [$row->enabled, $row->agentId, $row->saves]);
    }

    /**
     * A deleted row is brought back rather than a second one created: projectId is unique among all rows.
     *
     * @return void
     */
    public function testADeletedRowIsBroughtBack()
    {
        $deleted = $this->row(['projectId' => 'p1', 'enabled' => true, 'agentId' => 'agent-1', 'deleted' => true]);
        $coverage = $this->coverage(['projects' => ['ws-1' => ['p1']], 'rows' => ['p1' => $deleted]]);

        $coverage->apply((object) ['id' => 'agent-1', 'workspaceId' => 'ws-1']);

        $this->assertSame([], $coverage->created);
        $this->assertSame(['1', 'agent-1', 1], [$deleted->enabled, $deleted->agentId, $deleted->saves]);
    }

    /**
     * A failed row on a move is reported, not thrown.
     *
     * @return void
     */
    public function testAMovedProjectThatCannotBeCoveredReportsWhy()
    {
        $refused = $this->row(['projectId' => 'p9', 'enabled' => false, 'agentId' => null], 'The agent is not live.');
        $coverage = $this->coverage(['covering' => ['ws-1' => 'agent-1'], 'rows' => ['p9' => $refused]]);

        $this->assertSame('Could not save the AI settings of project p9: The agent is not live.', $coverage->projectMoved('p9', null, 'ws-1'));
    }

    /**
     * @param  array       $attributes
     * @param  string|null $refusal    The message its save fails with; null saves
     * @return object
     */
    private function row(array $attributes, $refusal = null)
    {
        $row = new FakeProjectaiRow($refusal);
        foreach ($attributes as $name => $value) {
            $row->$name = $value;
        }
        return $row;
    }

    /**
     * @param  array $state projects (workspace => ids), rows (project => row), enabled (agent => rows),
     *                      covering (workspace => agent), agents (agent => workspace)
     * @return WorkspaceAiCoverage
     */
    private function coverage(array $state = [])
    {
        $state += ['projects' => [], 'rows' => [], 'enabled' => [], 'covering' => [], 'agents' => []];
        $memberships = new class ($state['projects']) extends WorkspaceMemberships {
            private $projects;

            public function __construct(array $projects)
            {
                $this->projects = $projects;
            }

            public function projectIds($workspaceId)
            {
                return $this->projects[$workspaceId] ?? [];
            }
        };

        $agents = new class ($state['covering'], $state['agents']) extends CoveringAgents {
            private $covering;
            private $workspaces;

            public function __construct(array $covering, array $workspaces)
            {
                $this->covering = $covering;
                $this->workspaces = $workspaces;
            }

            public function of($workspaceId)
            {
                return $this->covering[$workspaceId] ?? null;
            }

            public function workspaceIdOf($agentId)
            {
                return $this->workspaces[$agentId] ?? null;
            }
        };

        return new class ($memberships, $agents, $state) extends WorkspaceAiCoverage {
            public $created = [];
            private $state;

            public function __construct($memberships, $agents, array $state)
            {
                parent::__construct($memberships, $agents);
                $this->state = $state;
            }

            protected function findRow($projectId)
            {
                return $this->state['rows'][$projectId] ?? null;
            }

            protected function enabledRowsOf($agentId)
            {
                return $this->state['enabled'][$agentId] ?? [];
            }

            protected function newRow()
            {
                $row = new FakeProjectaiRow(null);
                $this->created[] = $row;
                return $row;
            }
        };
    }
}
