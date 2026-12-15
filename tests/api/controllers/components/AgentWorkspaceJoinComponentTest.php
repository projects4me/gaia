<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Controller\Components;

use Gaia\Libraries\Workspaces\WorkspaceActivity;
use Gaia\MVC\REST\Controllers\Components\AgentWorkspaceJoinComponent;
use Gaia\MVC\REST\Controllers\Components\Events\MembershipLiveEventsComponent;
use PHPUnit\Framework\TestCase;

/**
 * Tests that a new agent's join is recorded once and published, and that an
 * agent that joined nothing announces nothing. The activity and the live
 * events are stubbed.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentWorkspaceJoinComponentTest extends TestCase
{
    /**
     * @var array What the stubs were called with
     */
    private $calls;

    protected function setUp(): void
    {
        $this->calls = ['activity' => [], 'published' => []];
    }

    public function testAJoinIsRecordedOnceAndPublished(): void
    {
        $memberships = [(object) ['id' => 'm1'], (object) ['id' => 'm2']];

        $this->component()->announce((object) ['workspaceId' => 'w1', 'userId' => 'u1'], $memberships);

        $this->assertSame([['w1', 'u1']], $this->calls['activity']);
        $this->assertSame([$memberships], $this->calls['published']);
    }

    public function testAnAgentThatJoinedNothingAnnouncesNothing(): void
    {
        $this->component()->announce((object) ['workspaceId' => 'w1', 'userId' => 'u1'], []);

        $this->assertSame(['activity' => [], 'published' => []], $this->calls);
    }

    /**
     * @return AgentWorkspaceJoinComponent
     */
    private function component()
    {
        $calls = &$this->calls;

        $activity = new class ($calls) extends WorkspaceActivity {
            private $calls;

            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function memberAdded($workspaceId, $userId)
            {
                $this->calls['activity'][] = [$workspaceId, $userId];
            }
        };

        $liveEvents = new class ($calls) extends MembershipLiveEventsComponent {
            private $calls;

            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function publishForMembers($models)
            {
                $this->calls['published'][] = $models;
            }
        };

        return new class ($activity, $liveEvents) extends AgentWorkspaceJoinComponent {
            private $activityStub;
            private $liveEventsStub;

            public function __construct($activity, $liveEvents)
            {
                $this->activityStub = $activity;
                $this->liveEventsStub = $liveEvents;
            }

            protected function activity()
            {
                return $this->activityStub;
            }

            protected function liveEvents()
            {
                return $this->liveEventsStub;
            }
        };
    }
}
