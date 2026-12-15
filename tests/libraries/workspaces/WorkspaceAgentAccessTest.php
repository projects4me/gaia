<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workspaces;

use Gaia\Exception\Access;
use Gaia\Libraries\Workspaces\WorkspaceAgentAccess;
use Gaia\Libraries\Workspaces\WorkspaceMemberships;
use PHPUnit\Framework\TestCase;

/**
 * Tests who may create an agent in a workspace (Workspaces D-006). The
 * memberships, the workspace lookup and the admin check are stubbed.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkspaceAgentAccessTest extends TestCase
{
    public function testAWorkspaceAdminMayCreateAnAgentAnywhere(): void
    {
        $this->access(true, true, ['p1'], [])->assertMayCreate('caller', 'w1');

        $this->addToAssertionCount(1);
    }

    public function testAMemberOfAWorkspaceProjectMayCreateAnAgentInIt(): void
    {
        $this->access(false, true, ['p1', 'p2'], ['p2'])->assertMayCreate('caller', 'w1');

        $this->addToAssertionCount(1);
    }

    public function testACallerOutsideTheWorkspaceIsRefused(): void
    {
        $this->expectException(Access::class);
        $this->expectExceptionMessage(WorkspaceAgentAccess::NOT_IN_WORKSPACE);

        $this->access(false, true, ['p1'], [])->assertMayCreate('caller', 'w1');
    }

    public function testACallerWithoutAUserIsRefused(): void
    {
        $this->expectException(Access::class);

        $this->access(false, true, ['p1'], ['p1'])->assertMayCreate(null, 'w1');
    }

    public function testAWorkspaceWithoutProjectsTakesAgentsFromAdminsOnly(): void
    {
        $this->access(true, true, [], [])->assertMayCreate('caller', 'w1');

        $this->expectException(Access::class);
        $this->access(false, true, [], [])->assertMayCreate('caller', 'w1');
    }

    public function testAMissingOrUnknownWorkspaceIsLeftToTheAgentValidation(): void
    {
        $this->access(false, true, ['p1'], [])->assertMayCreate('caller', '');
        $this->access(false, true, ['p1'], [])->assertMayCreate('caller', ['w1']);
        $this->access(false, false, ['p1'], [])->assertMayCreate('caller', 'w-unknown');

        $this->addToAssertionCount(3);
    }

    /**
     * @param  bool     $admin          Whether the caller is a workspace admin
     * @param  bool     $exists         Whether the workspace exists
     * @param  string[] $projectIds     The workspace's live projects
     * @param  string[] $memberOf       The ones the caller is a member of
     * @return WorkspaceAgentAccess
     */
    private function access($admin, $exists, array $projectIds, array $memberOf)
    {
        $memberships = new class ($projectIds, $memberOf) extends WorkspaceMemberships {
            private $projectIds;
            private $memberOf;

            public function __construct(array $projectIds, array $memberOf)
            {
                $this->projectIds = $projectIds;
                $this->memberOf = $memberOf;
            }

            public function projectIds($workspaceId)
            {
                return $this->projectIds;
            }

            public function projectIdsOfMember($userId, array $projectIds)
            {
                return array_values(array_intersect($projectIds, $this->memberOf));
            }
        };

        return new class ($memberships, $admin, $exists) extends WorkspaceAgentAccess {
            private $admin;
            private $exists;

            public function __construct($memberships, $admin, $exists)
            {
                parent::__construct($memberships);
                $this->admin = $admin;
                $this->exists = $exists;
            }

            protected function callerIsWorkspaceAdmin()
            {
                return $this->admin;
            }

            protected function workspaceExists($workspaceId)
            {
                return $this->exists;
            }
        };
    }
}
