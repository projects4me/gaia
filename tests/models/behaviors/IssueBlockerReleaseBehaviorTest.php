<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Agents\Blocks\AgentBlockers;
use Gaia\Libraries\Agents\Blocks\BlockerRelease;
use Gaia\Libraries\Issues\IssueDoneStatuses;
use Gaia\MVC\Models\Behaviors\issueBlockerReleaseBehavior;
use PHPUnit\Framework\TestCase;

/**
 * When an issue moves into a done status, the blocks that wait for it are released (Agent runtime D-005).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests\Models\Behaviors
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssueBlockerReleaseBehaviorTest extends TestCase
{
    public function testAnIssueMovedToDoneWithWaitingBlocksQueuesTheRelease()
    {
        $released = $this->update(['statusId' => 'new'], ['statusId' => 'done'], true);

        $this->assertSame(['i1'], $released);
    }

    public function testAnIssueWithoutWaitingBlocksQueuesNothing()
    {
        $this->assertSame([], $this->update(['statusId' => 'new'], ['statusId' => 'done'], false));
    }

    public function testAnIssueThatWasDoneAlreadyQueuesNothing()
    {
        $this->assertSame([], $this->update(['statusId' => 'closed'], ['statusId' => 'done'], true));
    }

    public function testAnIssueMovedToAnOpenStatusQueuesNothing()
    {
        $this->assertSame([], $this->update(['statusId' => 'new'], ['statusId' => 'review'], true));
    }

    public function testAChangeThatKeepsTheStatusIsNotLookedAt()
    {
        $this->assertSame([], $this->update(['statusId' => 'done'], ['statusId' => 'done', 'subject' => 'x'], true));
    }

    /**
     * Runs an update of issue i1 from the stored values to the new ones; done and closed are the done statuses.
     *
     * @param  array $stored
     * @param  array $values
     * @param  bool  $waiting Whether blocks wait for the issue.
     * @return string[] The issues whose release was queued.
     */
    private function update(array $stored, array $values, bool $waiting): array
    {
        $done = $this->createMock(IssueDoneStatuses::class);
        $done->method('isDoneStatus')->willReturnCallback(function ($projectId, $statusId) {
            return in_array($statusId, ['done', 'closed'], true);
        });
        $blockers = $this->createMock(AgentBlockers::class);
        $blockers->method('hasWaitingBlocks')->willReturn($waiting);
        $release = $this->createMock(BlockerRelease::class);
        $queued = new \ArrayObject();
        $release->method('queue')->willReturnCallback(function ($issueId) use ($queued) {
            $queued[] = $issueId;
        });
        $behavior = new class ($done, $blockers, $release) extends issueBlockerReleaseBehavior {
            private $parts;

            public function __construct($done, $blockers, $release)
            {
                parent::__construct([]);
                $this->parts = [$done, $blockers, $release];
            }

            protected function doneStatuses(): IssueDoneStatuses
            {
                return $this->parts[0];
            }

            protected function blockers(): AgentBlockers
            {
                return $this->parts[1];
            }

            protected function release(): BlockerRelease
            {
                return $this->parts[2];
            }
        };
        $base = ['id' => 'i1', 'projectId' => 'p1', 'status' => null];
        $model = ReleaseFakeModel::make($base + $values, $base + $stored);

        $behavior->notify('beforeValidationOnUpdate', $model);
        $behavior->notify('afterUpdate', $model);

        return $queued->getArrayCopy();
    }
}

/**
 * The fields and snapshot of an issue being updated.
 */
class ReleaseFakeModel extends \Phalcon\Mvc\Model
{
    private $fakeValues = [];

    private $fakeSnapshot = [];

    /**
     * A model without the ORM's constructor (no DI or metadata needed).
     *
     * @param  array $values
     * @param  array $snapshot
     * @return self
     */
    public static function make(array $values, array $snapshot): self
    {
        $model = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $model->fakeValues = $values;
        $model->fakeSnapshot = $snapshot;

        return $model;
    }

    /**
     * @param  string $attribute
     * @return mixed
     */
    public function readAttribute(string $attribute)
    {
        return $this->fakeValues[$attribute] ?? null;
    }

    /**
     * @return array
     */
    public function getSnapshotData(): array
    {
        return $this->fakeSnapshot;
    }
}
