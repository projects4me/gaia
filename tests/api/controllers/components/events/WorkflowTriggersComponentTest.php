<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Controller\Components\Events\WorkflowTriggers;

use Gaia\Libraries\Runtime\EventOrigin;
use Gaia\Libraries\Workflows\TriggerEventCatalog;
use Gaia\Libraries\Workflows\WorkflowChangeEvents;
use Gaia\MVC\REST\Controllers\Components\Events\WorkflowTriggersComponent;
use Phalcon\Events\Event;
use PHPUnit\Framework\TestCase;

/**
 * A record named like the Issue model.
 */
#[\AllowDynamicProperties]
class Issue
{
}

/**
 * Tests that a person's create or update hands the record to the outbox
 * inside the save's transaction, with the person as the origin, and that a
 * failure to write the outbox fails the write instead of being swallowed.
 * Which events a record raises is WorkflowTriggerPayloads' part
 * (WorkflowChangeOutboxTest).
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowTriggersComponentTest extends TestCase
{
    /**
     * @var array[] What the component handed over: [record, on, origin].
     */
    private $changed = [];

    protected function setUp(): void
    {
        $GLOBALS['currentUser'] = (object) ['id' => 'user-1', 'name' => 'Ada'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['currentUser']);
    }

    public function testACreateHandsTheRecordOverAsACreateByThePerson()
    {
        $issue = $this->issue();

        $this->component()->afterCreateInTransaction(new Event('rest:afterCreateInTransaction', $this), null, $issue);

        $this->assertCount(1, $this->changed);
        [$record, $on, $origin] = $this->changed[0];
        $this->assertSame($issue, $record);
        $this->assertSame(TriggerEventCatalog::ON_CREATE, $on);
        $this->assertSame(['type' => 'person', 'id' => 'user-1', 'chain' => [], 'depth' => 0], $origin->toArray());
    }

    public function testAnUpdateHandsTheRecordOverAsAnUpdateByThePerson()
    {
        $issue = $this->issue();
        $issue->audit = ['status' => ['old' => 'New', 'new' => 'Done']];

        $this->component()->afterUpdateInTransaction(new Event('rest:afterUpdateInTransaction', $this), null, $issue);

        $this->assertCount(1, $this->changed);
        $this->assertSame(TriggerEventCatalog::ON_UPDATE, $this->changed[0][1]);
        $this->assertSame(EventOrigin::TYPE_PERSON, $this->changed[0][2]->type());
    }

    public function testTheRequestNoLongerRunsWorkflowsAfterTheCommit()
    {
        $component = $this->component();

        $this->assertFalse(method_exists($component, 'afterCreate'));
        $this->assertFalse(method_exists($component, 'afterUpdate'));
    }

    public function testAFailingOutboxFailsTheWrite()
    {
        $component = new WorkflowTriggersComponent(new class implements WorkflowChangeEvents {
            public function changed($record, $on, EventOrigin $origin)
            {
                throw new \RuntimeException('outbox down');
            }
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('outbox down');

        $component->afterCreateInTransaction(new Event('rest:afterCreateInTransaction', $this), null, $this->issue());
    }

    public function testAWriteWithoutAUserIsRefused()
    {
        unset($GLOBALS['currentUser']);

        $this->expectException(\LogicException::class);

        $this->component()->afterCreateInTransaction(new Event('rest:afterCreateInTransaction', $this), null, $this->issue());
    }

    /**
     * @return WorkflowTriggersComponent
     */
    private function component()
    {
        $changed = &$this->changed;

        return new WorkflowTriggersComponent(new class($changed) implements WorkflowChangeEvents {
            private $changed;

            public function __construct(array &$changed)
            {
                $this->changed = &$changed;
            }

            public function changed($record, $on, EventOrigin $origin)
            {
                $this->changed[] = [$record, $on, $origin];
            }
        });
    }

    /**
     * @return Issue
     */
    private function issue()
    {
        $issue = new Issue();
        $issue->id = 'issue-1';
        $issue->projectId = 'project-1';

        return $issue;
    }
}
