<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Workflows\CreateIssueTargets;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use Gaia\Libraries\Workflows\WorkflowKind;
use Gaia\Libraries\Workflows\WorkflowRecords;
use PHPUnit\Framework\TestCase;

/**
 * The save and publish checks of a create_issue step (Workflows D-022): an integration flow names a project, the
 * project is in the workflow's workspace and a fixed type is one of the project's.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CreateIssueTargetsTest extends TestCase
{
    /**
     * @return void
     */
    public function testAnIntegrationFlowStepNeedsAProject()
    {
        $this->assertSame(
            CreateIssueTargets::PROJECT_REQUIRED,
            $this->targets()->configError(['subject' => 'x'], $this->workflow(WorkflowKind::INTEGRATION_FLOW))
        );
    }

    /**
     * @return void
     */
    public function testANonTextProjectOrTypeIsRefused()
    {
        $workflow = $this->workflow(WorkflowKind::INTEGRATION_FLOW);

        $this->assertSame('config.projectId names no project.', $this->targets()->configError(['projectId' => 123], $workflow));
        $this->assertSame('config.projectId names no project.', $this->targets()->configError(['projectId' => []], $workflow));
    }

    /**
     * @return void
     */
    public function testARecordEventWorkflowStepWithoutAProjectIsFine()
    {
        $this->assertNull($this->targets()->configError(['subject' => 'x', 'typeId' => 'type-far'], $this->workflow(WorkflowKind::BUSINESS)));
    }

    /**
     * @return void
     */
    public function testAProjectOfTheWorkspaceAndOneOfItsTypesAreFine()
    {
        $this->assertNull($this->targets()->configError(
            ['subject' => 'x', 'projectId' => 'project-1', 'typeId' => 'type-1'],
            $this->workflow(WorkflowKind::INTEGRATION_FLOW)
        ));
        $this->assertNull($this->targets()->configError(
            ['subject' => 'x', 'projectId' => 'project-1', 'typeId' => 'type-shared'],
            $this->workflow(WorkflowKind::INTEGRATION_FLOW)
        ));
    }

    /**
     * @return void
     */
    public function testAProjectOfAnotherWorkspaceIsRefused()
    {
        $this->assertSame(
            "config.projectId names project project-far, which is not in the workflow's workspace.",
            $this->targets()->configError(['subject' => 'x', 'projectId' => 'project-far'], $this->workflow(WorkflowKind::INTEGRATION_FLOW))
        );
    }

    /**
     * @return void
     */
    public function testATypeOfAnotherProjectIsRefused()
    {
        $this->assertSame(
            'config.typeId names issue type type-far, which is not a type of project project-1.',
            $this->targets()->configError(
                ['subject' => 'x', 'projectId' => 'project-1', 'typeId' => 'type-far'],
                $this->workflow(WorkflowKind::INTEGRATION_FLOW)
            )
        );
    }

    /**
     * @return void
     */
    public function testExpressionsAreLeftToTheRun()
    {
        $this->assertNull($this->targets()->configError(
            ['subject' => 'x', 'projectId' => '{event.project}', 'typeId' => 'type-far'],
            $this->workflow(WorkflowKind::INTEGRATION_FLOW)
        ));
        $this->assertNull($this->targets()->configError(
            ['subject' => 'x', 'projectId' => 'project-1', 'typeId' => ['expr' => ['var' => 'event.type']]],
            $this->workflow(WorkflowKind::INTEGRATION_FLOW)
        ));
    }

    /**
     * @return void
     */
    public function testPublishNamesTheStepAndSkipsOtherNodes()
    {
        $nodes = [
            ['id' => 't', 'name' => 'hook', 'category' => 'trigger', 'kind' => 'inbound_webhook', 'config' => []],
            ['id' => 'a', 'name' => 'Make issue', 'category' => 'action', 'kind' => 'create_issue', 'config' => ['subject' => 'x']],
            ['id' => 'b', 'name' => 'Other', 'category' => 'action', 'kind' => 'add_comment', 'config' => ['body' => 'x']],
        ];

        $this->assertSame(
            ["Create issue step 'Make issue': " . CreateIssueTargets::PROJECT_REQUIRED],
            $this->targets(WorkflowKind::INTEGRATION_FLOW)->errors('wf-1', $nodes)
        );
        $this->assertSame([], $this->targets(WorkflowKind::INTEGRATION_FLOW)->errors('wf-1', [$nodes[0], $nodes[2]]));
    }

    /**
     * @param  string $kind
     * @return array
     */
    private function workflow(string $kind): array
    {
        return ['id' => 'wf-1', 'kind' => $kind, 'workspaceId' => 'ws-1'];
    }

    /**
     * Targets over project-1 (ws-1, types type-1 and the shared type-shared) and project-far (ws-2, type type-far).
     *
     * @param  string $kind The kind of workflow wf-1, for publish
     * @return CreateIssueTargets
     */
    private function targets(string $kind = WorkflowKind::BUSINESS): CreateIssueTargets
    {
        $records = new class extends WorkflowRecords {
            public function project($projectId)
            {
                $projects = [
                    'project-1' => ['shortCode' => 'one', 'workspaceId' => 'ws-1'],
                    'project-far' => ['shortCode' => 'far', 'workspaceId' => 'ws-2'],
                ];

                return $projects[$projectId] ?? null;
            }

            public function issueTypeInProject($typeId, $projectId)
            {
                $types = ['type-1' => 'project-1', 'type-far' => 'project-far', 'type-shared' => null];

                return array_key_exists($typeId, $types) && ($types[$typeId] === null || $types[$typeId] === $projectId);
            }
        };
        $graph = new class ($this->workflow($kind)) extends WorkflowGraphReader {
            private $workflow;

            public function __construct(array $workflow)
            {
                $this->workflow = $workflow;
            }

            public function workflow($workflowId)
            {
                return $this->workflow;
            }
        };

        return new CreateIssueTargets($records, $graph);
    }
}
