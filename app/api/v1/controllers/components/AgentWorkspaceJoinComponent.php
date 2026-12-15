<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Libraries\Workspaces\WorkspaceActivity;
use Gaia\MVC\REST\Controllers\Components\Events\MembershipLiveEventsComponent;

/**
 * Announces a new agent's join of its workspace's projects (Workspaces
 * D-006) once the create has committed: one workspace activity for the join
 * (D-019) and `user.access.changed` for the agent's sockets. Both fail open.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\MVC\REST\Controllers\Components
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentWorkspaceJoinComponent
{
    /**
     * @param  \Gaia\MVC\Models\Agent $agent       The committed agent
     * @param  array                  $memberships The memberships the create gave it
     * @return void
     */
    public function announce($agent, array $memberships)
    {
        if (empty($memberships)) {
            return;
        }

        $this->activity()->memberAdded((string) $agent->workspaceId, (string) $agent->userId);
        $this->liveEvents()->publishForMembers($memberships);
    }

    /**
     * @return WorkspaceActivity
     */
    protected function activity()
    {
        return new WorkspaceActivity();
    }

    /**
     * @return MembershipLiveEventsComponent
     */
    protected function liveEvents()
    {
        return new MembershipLiveEventsComponent();
    }
}
