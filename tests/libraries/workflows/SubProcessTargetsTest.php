<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\SubProcessTargets;
use PHPUnit\Framework\TestCase;

/**
 * SubProcessTargets (Workflows D-011): at publish, the workflow a sub-process calls must exist in the caller's
 * workspace, have a published version starting with a called trigger, and take exactly the inputs passed.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SubProcessTargetsTest extends TestCase
{
    /**
     * @var InMemoryWorkflowVersions
     */
    private $versions;

    protected function setUp(): void
    {
        $this->versions = new InMemoryWorkflowVersions();
        $this->versions->publish('called', [
            [
                'id' => 't', 'name' => 't', 'category' => 'trigger', 'kind' => 'called',
                'config' => ['inputs' => ['title', 'n']],
            ],
        ], []);
        $this->versions->publish('evented', [
            ['id' => 't', 'name' => 't', 'category' => 'trigger', 'kind' => 'issue.created', 'config' => []],
        ], []);
    }

    public function testAMatchingCallPasses()
    {
        $this->assertSame([], $this->errors(['workflowId' => 'called', 'inputs' => ['n' => '1', 'title' => 'x']]));
    }

    public function testALoopMustCallAWorkflowTakingItemAndIndex()
    {
        $this->versions->publish('each', [
            [
                'id' => 't', 'name' => 't', 'category' => 'trigger', 'kind' => 'called',
                'config' => ['inputs' => ['index', 'item']],
            ],
        ], []);
        $loop = function (string $workflowId): array {
            return $this->targets()->errors('caller', [[
                'id' => 'l', 'name' => 'Each', 'category' => 'flow', 'kind' => 'loop_over',
                'config' => ['items' => '{resource.subtasks}', 'workflowId' => $workflowId],
            ]]);
        };

        $this->assertSame([], $loop('each'));
        $this->assertSame(["Loop 'Each' must pass the inputs the called workflow takes: title, n."], $loop('called'));
        $this->assertSame(["Loop 'Each' calls a workflow that does not exist."], $loop('gone'));
    }

    public function testNodesThatCallNothingAreNotChecked()
    {
        $this->assertSame([], $this->targets()->errors('caller', [
            ['id' => 'a', 'name' => 'Ask', 'category' => 'actor', 'kind' => 'ask_user', 'config' => []],
        ]));
    }

    /**
     * @dataProvider refusedCalls
     */
    public function testARefusedCallIsReported(array $config, string $message)
    {
        $this->assertSame(["Sub-process 'Call' {$message}"], $this->errors($config));
    }

    public static function refusedCalls()
    {
        return [
            'missing workflow' => [['workflowId' => 'gone'], 'calls a workflow that does not exist.'],
            'other workspace' => [['workflowId' => 'elsewhere'], 'calls a workflow of another workspace.'],
            'not published' => [['workflowId' => 'draft'],
                'calls a workflow whose published version does not start with a called trigger.'],
            'not called' => [['workflowId' => 'evented'],
                'calls a workflow whose published version does not start with a called trigger.'],
            'missing input' => [['workflowId' => 'called', 'inputs' => ['title' => 'x']],
                'must pass the inputs the called workflow takes: title, n.'],
            'unknown input' => [
                ['workflowId' => 'called', 'inputs' => ['title' => 'x', 'n' => '1', 'extra' => '2']],
                'must pass the inputs the called workflow takes: title, n.'],
        ];
    }

    /**
     * @param array $config
     * @return string[]
     */
    private function errors(array $config): array
    {
        return $this->targets()->errors('caller', [
            ['id' => 's', 'name' => 'Call', 'category' => 'flow', 'kind' => 'sub_process', 'config' => $config],
        ]);
    }

    /**
     * @return SubProcessTargets The workflows caller, called, evented and draft in workspace ws, elsewhere in another.
     */
    private function targets(): SubProcessTargets
    {
        return new class ($this->versions) extends SubProcessTargets {
            protected function workspaceOf(string $workflowId): ?array
            {
                $workspaces = [
                    'caller' => 'ws', 'called' => 'ws', 'evented' => 'ws', 'draft' => 'ws', 'each' => 'ws',
                    'elsewhere' => 'other',
                ];

                return isset($workspaces[$workflowId]) ? ['workspaceId' => $workspaces[$workflowId]] : null;
            }
        };
    }
}
