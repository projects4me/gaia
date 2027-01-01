<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Issues;

use Gaia\Libraries\Issues\IssueLookupRules;
use Gaia\Libraries\Issues\IssueLookups;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for IssueLookupRules over fake lookups: project p1 has status s1 ("Open") and milestone m1, type t1 is
 * usable there; status s9, type t9 and milestone m9 belong to another project.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssueLookupRulesTest extends TestCase
{
    /**
     * @return void
     */
    public function testAValidIssuePassesAndGetsItsStatusName()
    {
        $result = $this->rules()->check('p1', [
            'priority' => 'high', 'statusId' => 's1', 'typeId' => 't1', 'milestoneId' => 'm1',
        ]);

        $this->assertSame([], $result['errors']);
        $this->assertSame(['status' => 'Open'], $result['values']);
    }

    /**
     * @return void
     */
    public function testAPriorityLabelIsStoredAsItsKey()
    {
        $result = $this->rules()->check('p1', ['priority' => 'Medium']);

        $this->assertSame([], $result['errors']);
        $this->assertSame(['priority' => 'medium'], $result['values']);
    }

    /**
     * @return void
     */
    public function testAnUnknownPriorityIsRefusedWithTheKeys()
    {
        $result = $this->rules()->check('p1', ['priority' => 'Urgent']);

        $this->assertSame(
            ['priority' => 'Priority "Urgent" is not one of blocker, critical, high, medium, low.'],
            $result['errors']
        );
    }

    /**
     * @return void
     */
    public function testLookupsOfAnotherProjectAreRefusedOneMessageEach()
    {
        $result = $this->rules()->check('p1', ['statusId' => 's9', 'typeId' => 't9', 'milestoneId' => 'm9']);

        $this->assertSame([
            'statusId' => 'Status "s9" is not a status of this project.',
            'typeId' => 'Type "t9" is not an issue type of this project.',
            'milestoneId' => 'Milestone "m9" is not a milestone of this project.',
        ], $result['errors']);
    }

    /**
     * @return void
     */
    public function testAnEmptyMilestonePassesButAnEmptyStatusOrTypeDoesNot()
    {
        $result = $this->rules()->check('p1', ['milestoneId' => null, 'statusId' => '', 'typeId' => null]);

        $this->assertSame(['statusId', 'typeId'], array_keys($result['errors']));
    }

    /**
     * @return void
     */
    public function testFieldsNotGivenAreNotChecked()
    {
        $this->assertSame(['values' => [], 'errors' => []], $this->rules()->check('p1', ['subject' => 'x']));
    }

    /**
     * @return void
     */
    public function testANewIssueGetsTheDefaultPriorityAndTheFirstStatus()
    {
        $defaults = $this->rules()->defaults('p1', ['priority' => '', 'statusId' => null]);

        $this->assertSame(['priority' => 'medium', 'statusId' => 's1', 'status' => 'Open'], $defaults);
    }

    /**
     * @return void
     */
    public function testGivenValuesAreNotDefaulted()
    {
        $this->assertSame([], $this->rules()->defaults('p1', ['priority' => 'low', 'statusId' => 's1']));
    }

    /**
     * @return void
     */
    public function testNoStatusDefaultWhenThereIsNoStatusAtAll()
    {
        $this->assertSame(['priority' => 'medium'], $this->rules()->defaults('p0', []));
    }

    /**
     * @return void
     */
    public function testANewIssueGivenOnlyAStatusNameGetsThatStatus()
    {
        $defaults = $this->rules()->defaults('p1', ['priority' => 'low', 'statusId' => '', 'status' => 'Review']);

        $this->assertSame(['statusId' => 's2', 'status' => 'Review'], $defaults);
    }

    /**
     * @return void
     */
    public function testAnUnknownStatusNameFallsBackToTheFirstStatus()
    {
        $defaults = $this->rules()->defaults('p1', ['priority' => 'low', 'status' => 'Nope']);

        $this->assertSame(['statusId' => 's1', 'status' => 'Open'], $defaults);
    }

    /**
     * @return IssueLookupRules
     */
    private function rules()
    {
        return new IssueLookupRules(new class extends IssueLookups {
            public function statusById(string $projectId, string $statusId): ?array
            {
                return $projectId === 'p1' && $statusId === 's1' ? ['id' => 's1', 'name' => 'Open'] : null;
            }

            public function status(string $projectId, string $status): ?array
            {
                return $projectId === 'p1' && $status === 'Review' ? ['id' => 's2', 'name' => 'Review'] : null;
            }

            public function firstStatus(string $projectId): ?array
            {
                return $projectId === 'p1' ? ['id' => 's1', 'name' => 'Open'] : null;
            }

            public function typeInProject(string $typeId, string $projectId): bool
            {
                return $typeId === 't1' && $projectId === 'p1';
            }

            public function milestoneInProject(string $milestoneId, string $projectId): bool
            {
                return $milestoneId === 'm1' && $projectId === 'p1';
            }
        });
    }
}
