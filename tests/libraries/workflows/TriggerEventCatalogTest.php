<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Events\EventRegistry;
use Gaia\Libraries\Workflows\ModelFieldTypes;
use Gaia\Libraries\Workflows\NodeConfigRules;
use Gaia\Libraries\Workflows\NodeKindCatalog;
use Gaia\Libraries\Workflows\TriggerEventCatalog;
use Gaia\Libraries\Workflows\TriggerEventDescriber;
use Gaia\MVC\REST\Controllers\Components\Events\Support\EventNames;
use PHPUnit\Framework\TestCase;

/**
 * Tests the trigger event catalog: which writes raise which events, that the
 * node kinds offer exactly its triggers, and the editor's description of
 * them, read from the real model metadata.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TriggerEventCatalogTest extends TestCase
{
    public function testACreateRaisesTheModelsCreateEvents()
    {
        $catalog = new TriggerEventCatalog();

        $this->assertSame([EventNames::ISSUE_CREATED], $catalog->raisedBy('Issue', TriggerEventCatalog::ON_CREATE));
        $this->assertSame(['comment.added'], $catalog->raisedBy('Comment', TriggerEventCatalog::ON_CREATE));
        $this->assertSame(['time.logged'], $catalog->raisedBy('Timelog', TriggerEventCatalog::ON_CREATE));
        $this->assertSame([], $catalog->raisedBy('Milestone', TriggerEventCatalog::ON_CREATE));
    }

    public function testAnUpdateRaisesTheEventsWatchingAChangedField()
    {
        $catalog = new TriggerEventCatalog();

        $this->assertSame(
            ['issue.modified', 'issue.assignee.changed'],
            $catalog->raisedBy('Issue', TriggerEventCatalog::ON_UPDATE, self::audit(['assignee', 'dateModified']))
        );
        $this->assertSame(
            ['issue.modified', 'issue.status.changed'],
            $catalog->raisedBy('Issue', TriggerEventCatalog::ON_UPDATE, self::audit(['statusId']))
        );
        $this->assertSame(
            ['issue.modified'],
            $catalog->raisedBy('Issue', TriggerEventCatalog::ON_UPDATE, self::audit(['subject']))
        );
        $this->assertSame(
            ['wiki.modified'],
            $catalog->raisedBy('Wiki', TriggerEventCatalog::ON_UPDATE, self::audit(['markUp']))
        );
    }

    public function testBookkeepingAloneIsNoModification()
    {
        $this->assertSame([], (new TriggerEventCatalog())->raisedBy(
            'Issue',
            TriggerEventCatalog::ON_UPDATE,
            self::audit(['dateModified', 'modifiedUser', 'modifiedUserName', 'lastActivityDate'])
        ));
    }

    public function testATransitionIsRaisedOnlyWhenItsFieldChangesToItsValue()
    {
        $catalog = new TriggerEventCatalog();
        $update = function (array $audit) use ($catalog) {
            return $catalog->raisedBy('Milestone', TriggerEventCatalog::ON_UPDATE, $audit);
        };
        $completed = [EventNames::MILESTONE_COMPLETED];

        $this->assertSame($completed, $update([
            'status' => ['old' => 'in_progress', 'new' => 'completed'],
            'dateModified' => ['old' => 'a', 'new' => 'b'],
        ]));
        $this->assertSame($completed, $update(['status' => ['old' => null, 'new' => 'completed']]));
        $this->assertSame([], $update(['status' => ['old' => 'completed', 'new' => 'completed']]));
        $this->assertSame([], $update(['status' => ['old' => 'completed', 'new' => 'in_progress']]));
        $this->assertSame([], $update(['status' => ['old' => 'new', 'new' => 'in_progress']]));
        $this->assertSame([], $update(['name' => ['old' => 'v1', 'new' => 'v2']]));
        $this->assertSame([], $catalog->raisedBy('Milestone', TriggerEventCatalog::ON_CREATE));
    }

    public function testAnEventWithoutATransitionIgnoresTheValues()
    {
        $this->assertSame(
            ['issue.modified', 'issue.status.changed'],
            (new TriggerEventCatalog())->raisedBy(
                'Issue',
                TriggerEventCatalog::ON_UPDATE,
                ['status' => ['old' => 'Done', 'new' => 'Done']]
            )
        );
    }

    public function testADisabledOrNonWorkflowEventIsNeitherOfferedNorRaised()
    {
        $entry = function (array $channels, $enabled) {
            return [
                'channels' => $channels,
                'enabled' => $enabled,
                'scopes' => ['project'],
                'source' => ['model' => 'Issue', 'on' => 'create', 'label' => 'X', 'fields' => []],
            ];
        };
        $catalog = new TriggerEventCatalog(new EventRegistry([
            'issue.created' => $entry(['workflow'], true),
            'wiki.created' => $entry(['workflow'], false),
            'comment.added' => $entry(['hermes'], true),
        ]));

        $this->assertSame(['issue.created'], $catalog->names());
        $this->assertFalse($catalog->has('wiki.created'));
        $this->assertFalse($catalog->has('comment.added'));
        $this->assertSame(['Issue'], $catalog->models());
        $this->assertSame(['issue.created'], $catalog->raisedBy('Issue', TriggerEventCatalog::ON_CREATE));

        $disabled = new TriggerEventCatalog(new EventRegistry(['issue.created' => $entry(['workflow'], false)]));
        $this->assertSame([], $disabled->names());
        $this->assertSame([], $disabled->raisedBy('Issue', TriggerEventCatalog::ON_CREATE));
    }

    public function testSharedEventsKeepTheirLiveEventNames()
    {
        $names = (new TriggerEventCatalog())->names();

        $this->assertContains(EventNames::ISSUE_CREATED, $names);
        $this->assertContains(EventNames::ISSUE_STATUS_CHANGED, $names);
        $this->assertContains(EventNames::ISSUE_ASSIGNEE_CHANGED, $names);
        $this->assertContains(EventNames::MILESTONE_COMPLETED, $names);
    }

    public function testTriggerKindsAreTheCatalogEventsAndTheSchedule()
    {
        $kinds = new NodeKindCatalog();
        $expected = array_merge((new TriggerEventCatalog())->names(), [TriggerEventCatalog::SCHEDULE]);

        foreach ($expected as $name) {
            $this->assertTrue($kinds->has(NodeKindCatalog::TRIGGER, $name), $name);
            $this->assertSame(['next'], $kinds->ports(NodeKindCatalog::TRIGGER, $name, []));
        }
        $this->assertFalse($kinds->has(NodeKindCatalog::TRIGGER, 'milestone.created'));
        $this->assertSame(
            [
                'cron' => ['type' => 'cron', 'required' => true],
                'timezone' => ['type' => 'timezone', 'required' => false],
                'misfirePolicy' => ['type' => 'misfire', 'required' => false],
            ],
            $kinds->configFields(NodeKindCatalog::TRIGGER, TriggerEventCatalog::SCHEDULE)
        );
        $this->assertSame(['condition', 'actor', 'action', 'timer', 'flow'], array_slice($kinds->categories(), 1));
    }

    public function testAScheduleNeedsAValidCron()
    {
        $rules = new NodeConfigRules();

        $this->assertSame([], $rules->errors('trigger', 'schedule', ['cron' => '0 9 * * 1-5']));
        $this->assertSame(
            ["config.cron has a hour out of range 0-23 in '25'."],
            $rules->errors('trigger', 'schedule', ['cron' => '0 25 * * *'])
        );
        $this->assertSame(['config.cron is required for schedule.'], $rules->errors('trigger', 'schedule', []));
    }

    public function testFieldTypesComeFromTheModelMetadata()
    {
        $types = (new ModelFieldTypes())->forModel('Issue');

        $this->assertSame('string', $types['subject']);
        $this->assertSame('number', $types['issueNumber']);
        $this->assertSame('datetime', $types['dateCreated']);
        $this->assertArrayNotHasKey('deleted', $types);
        $this->assertSame([], (new ModelFieldTypes())->forModel('../Issue'));
    }

    public function testDescribesEachTriggerForTheEditor()
    {
        $triggers = [];
        foreach ((new TriggerEventDescriber())->all() as $trigger) {
            $triggers[$trigger['name']] = $trigger;
        }

        $this->assertSame(
            array_merge((new TriggerEventCatalog())->names(), [TriggerEventCatalog::SCHEDULE]),
            array_keys($triggers)
        );

        $assignee = $triggers['issue.assignee.changed'];
        $this->assertSame('Issue', $assignee['module']);
        $this->assertSame(['assignee'], $assignee['watchedFields']);
        $paths = array_column($assignee['fields'], 'type', 'path');
        $this->assertSame('string', $paths['issue.subject']);
        $this->assertSame('string', $paths['changes.assignee.before']);
        $this->assertSame('string', $paths['actor.name']);
        $this->assertArrayNotHasKey('changes.subject.after', $paths);

        $created = array_column($triggers['issue.created']['fields'], 'type', 'path');
        $this->assertArrayNotHasKey('changes.subject.after', $created);

        $modified = array_column($triggers['issue.modified']['fields'], 'type', 'path');
        $this->assertSame('string', $modified['changes.subject.after']);
        $this->assertArrayNotHasKey('changes.dateModified.after', $modified);

        $completed = $triggers[EventNames::MILESTONE_COMPLETED];
        $this->assertSame('Milestone', $completed['module']);
        $this->assertSame('Milestone completed', $completed['label']);
        $this->assertSame(['status'], $completed['watchedFields']);
        $paths = array_column($completed['fields'], 'type', 'path');
        $this->assertArrayHasKey('milestone.name', $paths);
        $this->assertArrayHasKey('changes.status.after', $paths);

        $this->assertNull($triggers['schedule']['module']);
        $this->assertSame(
            ['projectId', 'occurredAt', 'schedule.cron', 'schedule.firedAt'],
            array_column($triggers['schedule']['fields'], 'path')
        );
    }

    /**
     * An update's audit that changed the fields.
     *
     * @param  string[] $fields
     * @return array
     */
    private static function audit(array $fields)
    {
        return array_fill_keys($fields, ['old' => 'a', 'new' => 'b']);
    }
}
