<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Issues\IssueLookupRules;
use Gaia\Libraries\Issues\IssueLookups;
use Gaia\Libraries\Workflows\LookupValueTargets;
use Gaia\Libraries\Workflows\WorkflowGraphReader;
use PHPUnit\Framework\TestCase;

/**
 * Publish refuses literal lookup values that do not exist (Workflows D-025).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LookupValueTargetsTest extends TestCase
{
    /**
     * @return void
     */
    public function testAnUnknownPriorityIsRefusedAndKnownOnesPass()
    {
        $this->assertCount(1, $this->errors([$this->step('create_issue', ['priority' => 'Urgent'])]));
        $this->assertStringContainsString('Urgent', $this->errors([$this->step('create_issue', ['priority' => 'Urgent'])])[0]);
        $this->assertSame([], $this->errors([$this->step('create_issue', ['priority' => 'Medium'])]));
        $this->assertSame([], $this->errors([$this->step('create_issue', ['priority' => 'high'])]));
    }

    /**
     * @return void
     */
    public function testAnUnknownStatusInTheLiteralProjectIsRefused()
    {
        $errors = $this->errors([$this->step('create_issue', ['projectId' => 'p1', 'status' => 'Nope'])]);

        $this->assertCount(1, $errors);
        $this->assertStringContainsString("Step 'S'", $errors[0]);
        $this->assertStringContainsString('"Nope"', $errors[0]);
        $this->assertSame([], $this->errors([$this->step('create_issue', ['projectId' => 'p1', 'status' => 'Open'])]));
    }

    /**
     * @return void
     */
    public function testSetFieldMilestoneOfAnotherProjectInAOneProjectWorkflowIsRefused()
    {
        $errors = $this->errors([$this->step('set_field', ['field' => 'milestoneId', 'value' => 'm-other'])], ['p1']);

        $this->assertCount(1, $errors);
        $this->assertSame([], $this->errors([$this->step('set_field', ['field' => 'milestoneId', 'value' => 'm-ok'])], ['p1']));
    }

    /**
     * @return void
     */
    public function testTypeAndMilestoneAreSkippedWithoutAKnownProject()
    {
        $steps = [
            $this->step('set_field', ['field' => 'milestoneId', 'value' => 'm-other']),
            $this->step('create_issue', ['typeId' => 'bad']),
        ];

        $this->assertSame([], $this->errors($steps, ['p1', 'p2']));
    }

    /**
     * @return void
     */
    public function testStatusWithoutAKnownProjectMustExistInSomeScopeProject()
    {
        $this->assertSame([], $this->errors([$this->step('set_status', ['status' => 'Open'])], ['p1', 'p2']));
        $this->assertCount(1, $this->errors([$this->step('set_status', ['status' => 'Nope'])], ['p1', 'p2']));
    }

    /**
     * @return void
     */
    public function testStatusMayExistOnlyGloballyOrOnlyInALaterScopeProject()
    {
        $this->assertSame([], $this->errors([$this->step('set_status', ['status' => 'Global'])], ['p1', 'p2']));
        $this->assertSame([], $this->errors([$this->step('set_status', ['status' => 'Second'])], ['p1', 'p2']));
        $this->assertCount(1, $this->errors([$this->step('set_status', ['status' => 'Second'])], ['p1']));
    }

    /**
     * @return void
     */
    public function testAStatusIsNotJudgedWithoutAProjectAndScope()
    {
        $this->assertSame([], $this->errors([$this->step('set_status', ['status' => 'Nope'])], []));
    }

    /**
     * @return void
     */
    public function testProjectComesFromTheLiteralThenTheOneProjectScope()
    {
        $scoped = $this->step('create_issue', ['status' => 'Second', 'typeId' => 'good']);
        $this->assertCount(1, $this->errors([$scoped], ['p1']));
        $this->assertSame([], $this->errors([$this->step('create_issue', ['projectId' => 'p2', 'status' => 'Second'])], ['p1']));
        $this->assertCount(1, $this->errors([$this->step('create_issue', ['typeId' => 'bad'])], ['p1']));
        $this->assertSame([], $this->errors([$this->step('create_issue', ['projectId' => 'p1', 'typeId' => 'good'])]));
        $this->assertSame([], $this->errors([$this->step('set_status', ['status' => 'Open'])], ['p1']));
        $this->assertCount(1, $this->errors([$this->step('set_status', ['status' => 'Nope'])], ['p1']));
    }

    /**
     * @return void
     */
    public function testExpressionsAndOtherFieldsAreNotChecked()
    {
        $steps = [
            $this->step('create_issue', ['priority' => '{trigger.priority}', 'status' => '{"expr":1}', 'typeId' => ['expr' => []]]),
            $this->step('set_field', ['field' => 'name', 'value' => 'Nope']),
            $this->step('set_status', ['status' => '{issue.status}']),
        ];

        $this->assertSame([], $this->errors($steps, ['p1']));
    }

    /**
     * @param  array    $steps
     * @param  string[] $scope
     * @return string[]
     */
    private function errors(array $steps, array $scope = []): array
    {
        $lookups = $this->createMock(IssueLookups::class);
        $lookups->method('status')->willReturnCallback(function ($project, $status) {
            $known = ['Open' => ['p1', ''], 'Global' => [''], 'Second' => ['p2']];

            return in_array($project, $known[$status] ?? [], true) ? ['id' => 's1', 'name' => $status] : null;
        });
        $lookups->method('milestoneInProject')->willReturnCallback(function ($id, $project) {
            return $id === 'm-ok' && $project === 'p1';
        });
        $lookups->method('typeInProject')->willReturnCallback(function ($id, $project) {
            return $id === 'good' && $project === 'p1';
        });
        $graph = $this->createMock(WorkflowGraphReader::class);
        $graph->method('workflow')->willReturn(['scope' => $scope]);

        return (new LookupValueTargets(new IssueLookupRules($lookups), $lookups, $graph))->errors('w1', $steps);
    }

    /**
     * @param  string $kind
     * @param  array  $config
     * @return array
     */
    private function step(string $kind, array $config): array
    {
        return ['category' => 'action', 'kind' => $kind, 'name' => 'S', 'config' => $config];
    }
}
