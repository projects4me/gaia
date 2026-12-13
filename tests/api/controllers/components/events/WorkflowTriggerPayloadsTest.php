<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Controller\Components\Events\WorkflowTriggerPayloads;

use Gaia\Libraries\Workflows\TriggerEventCatalog;
use Gaia\MVC\REST\Controllers\Components\Events\WorkflowTriggerPayloads;
use PHPUnit\Framework\TestCase;

/**
 * A record named like the Issue model, which is what the payloads read.
 */
#[\AllowDynamicProperties]
class Issue
{
}

/**
 * A milestone record: only its update to completed raises a trigger event.
 */
#[\AllowDynamicProperties]
class Milestone
{
}

/**
 * Tests the trigger events a create or update raises and their payloads
 * (moved here from WorkflowTriggersComponentTest when the component started
 * writing them to the outbox).
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowTriggerPayloadsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['currentUser'] = (object) ['id' => 'user-1', 'name' => 'Ada'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['currentUser']);
    }

    public function testACreateRaisesTheCreateEvent()
    {
        $events = $this->of($this->issue(['id' => 'issue-1', 'subject' => 'New']), TriggerEventCatalog::ON_CREATE, []);

        $this->assertSame(['issue.created'], array_column($events, 'eventName'));
        $payload = $events[0];
        $this->assertSame('project-1', $payload['projectId']);
        $this->assertSame(['type' => 'issue', 'id' => 'issue-1'], $payload['resource']);
        $this->assertSame(['id' => 'user-1', 'name' => 'Ada'], $payload['actor']);
        $this->assertSame('New', $payload['issue']['subject']);
        $this->assertArrayNotHasKey('audit', $payload['issue']);
        $this->assertSame([], $payload['changes']);
    }

    public function testAnUpdateRaisesEachEventWatchingAChangedField()
    {
        $audit = [
            'status' => ['old' => 'New', 'new' => 'Done'],
            'dateModified' => ['old' => 'a', 'new' => 'b'],
        ];
        $events = $this->of($this->issue(['id' => 'issue-1', 'status' => 'Done', 'audit' => $audit]), TriggerEventCatalog::ON_UPDATE, $audit);

        $this->assertSame(['issue.modified', 'issue.status.changed'], array_column($events, 'eventName'));
        $this->assertSame(['status' => ['before' => 'New', 'after' => 'Done']], $events[1]['changes']);
    }

    public function testCompletingAMilestoneRaisesMilestoneCompleted()
    {
        $status = ['old' => 'in_progress', 'new' => 'completed'];
        $events = $this->of($this->milestone($status), TriggerEventCatalog::ON_UPDATE, ['status' => $status]);

        $this->assertSame(['milestone.completed'], array_column($events, 'eventName'));
        $payload = $events[0];
        $this->assertSame('project-1', $payload['projectId']);
        $this->assertSame(['type' => 'milestone', 'id' => 'milestone-1'], $payload['resource']);
        $this->assertSame('Release 1', $payload['milestone']['name']);
        $this->assertSame(['status' => ['before' => 'in_progress', 'after' => 'completed']], $payload['changes']);
    }

    public function testOtherMilestoneUpdatesRaiseNothing()
    {
        foreach ([['old' => 'completed', 'new' => 'completed'], ['old' => 'new', 'new' => 'in_progress']] as $status) {
            $this->assertSame([], $this->of($this->milestone($status), TriggerEventCatalog::ON_UPDATE, ['status' => $status]));
        }
    }

    public function testACreateOfAModelThatRaisesNoCreateEventRaisesNothing()
    {
        $milestone = new Milestone();
        $milestone->id = 'milestone-1';
        $milestone->projectId = 'project-1';

        $this->assertSame([], $this->of($milestone, TriggerEventCatalog::ON_CREATE, []));
    }

    /**
     * @param  object $model
     * @param  string $on
     * @param  array  $audit
     * @return array[]
     */
    private function of($model, $on, array $audit)
    {
        return (new WorkflowTriggerPayloads())->of($model, $on, $audit);
    }

    /**
     * @param  array $status The status change: ['old' => ..., 'new' => ...].
     * @return Milestone
     */
    private function milestone(array $status)
    {
        $milestone = new Milestone();
        $milestone->id = 'milestone-1';
        $milestone->projectId = 'project-1';
        $milestone->name = 'Release 1';
        $milestone->status = $status['new'];
        $milestone->audit = ['status' => $status];

        return $milestone;
    }

    /**
     * @param  array $values
     * @return Issue
     */
    private function issue(array $values)
    {
        $issue = new Issue();
        $issue->projectId = 'project-1';
        foreach ($values as $name => $value) {
            $issue->$name = $value;
        }

        return $issue;
    }
}
