<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

use PHPUnit\Framework\TestCase;
use Gaia\Libraries\Agents\AgentLifecycle;
use Gaia\Libraries\Agents\AgentUserPolicy;
use Gaia\Libraries\Workspaces\MembershipSync;
use Gaia\Libraries\Workspaces\WorkspaceMemberships;
use Gaia\MVC\Models\Membership;
use Gaia\MVC\Models\Agent;
use Gaia\MVC\Models\User;

/**
 * Tests that an agent's users row and agents row are created and deleted
 * together, and the rules the user endpoints apply to agent users.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class AgentLifecycleTest extends TestCase
{
    /**
     * Human user the agents are created by and sponsored by.
     */
    public const SPONSOR_ID = 'test-user-agent-sponsor';

    /**
     * A project of the test workspace.
     */
    public const PROJECT_ID = 'unit-agent-project-1';

    public static function setUpBeforeClass(): void
    {
        global $currentUser;

        AgentTestFixtures::ensureHumanUser(self::SPONSOR_ID, 'agent-sponsor@gaia.test');
        $currentUser = User::findFirstById(self::SPONSOR_ID);
    }

    public static function tearDownAfterClass(): void
    {
        AgentTestFixtures::purge();
        AgentTestFixtures::deleteProject(self::PROJECT_ID);
        AgentTestFixtures::deleteUser(self::SPONSOR_ID);
    }

    protected function setUp(): void
    {
        AgentTestFixtures::purge();
        AgentTestFixtures::deleteProject(self::PROJECT_ID);
    }

    public function testCreateMakesTheAgentAMemberOfItsWorkspaceProjects(): void
    {
        AgentTestFixtures::ensureProject(self::PROJECT_ID, self::SPONSOR_ID);
        $committed = null;

        $agent = (new AgentLifecycle())->create([
            'workspaceId' => AgentTestFixtures::WORKSPACE_ID,
            'name' => 'Unit Agent Joins',
            'email' => 'unit-agent-joins@gaia.test',
        ], function ($agent, array $memberships) use (&$committed) {
            $committed = [$agent, $memberships];
        });

        $membership = Membership::findFirst([
            'conditions' => 'projectId = :projectId: AND userId = :userId:',
            'bind' => ['projectId' => self::PROJECT_ID, 'userId' => $agent->userId],
        ]);
        $this->assertNotEmpty($membership, 'The new agent is a member of its workspace project');
        $this->assertSame($agent, $committed[0], 'The after-commit callback gets the agent');
        $this->assertCount(1, $committed[1]);
        $this->assertSame((string) $membership->id, (string) $committed[1][0]->id);
    }

    public function testCreateInAWorkspaceWithoutProjectsJoinsNothing(): void
    {
        $committed = null;

        $agent = (new AgentLifecycle())->create([
            'workspaceId' => AgentTestFixtures::WORKSPACE_ID,
            'name' => 'Unit Agent Alone',
            'email' => 'unit-agent-alone@gaia.test',
        ], function ($agent, array $memberships) use (&$committed) {
            $committed = $memberships;
        });

        $this->assertSame([], $committed, 'The callback runs with no memberships');
        $this->assertEmpty(Membership::findFirst([
            'conditions' => 'userId = :userId:',
            'bind' => ['userId' => $agent->userId],
        ]), 'The agent of a workspace without projects is a member of nothing');
    }

    public function testAFailingAfterCommitCallbackDoesNotFailTheCommittedCreate(): void
    {
        $agent = (new AgentLifecycle())->create([
            'workspaceId' => AgentTestFixtures::WORKSPACE_ID,
            'name' => 'Unit Agent Announced',
            'email' => 'unit-agent-announced@gaia.test',
        ], function () {
            throw new \RuntimeException('Hermes is down');
        });

        $this->assertNotEmpty(Agent::findFirstById($agent->id), 'The committed agent is kept');
    }

    public function testAFailedJoinRollsBackTheAgentAndItsUser(): void
    {
        AgentTestFixtures::ensureProject(self::PROJECT_ID, self::SPONSOR_ID);
        $lifecycle = new class () extends AgentLifecycle {
            protected function membershipSync()
            {
                return new class () extends MembershipSync {
                    public function agentCreated($userId, $workspaceId)
                    {
                        // The first membership is written, then the next one fails.
                        (new WorkspaceMemberships())->add(AgentLifecycleTest::PROJECT_ID, $userId);
                        throw new \RuntimeException('Could not add the workspace membership: unit');
                    }
                };
            }
        };
        $called = false;

        try {
            $lifecycle->create([
                'workspaceId' => AgentTestFixtures::WORKSPACE_ID,
                'name' => 'Unit Agent Unjoined',
                'email' => 'unit-agent-unjoined@gaia.test',
            ], function () use (&$called) {
                $called = true;
            });
            $this->fail('A failed join must fail the create');
        } catch (\RuntimeException $e) {
            $this->assertSame('Could not add the workspace membership: unit', $e->getMessage());
        }

        $this->assertNull(User::findFirstByEmail('unit-agent-unjoined@gaia.test'));
        $this->assertEmpty(Agent::findFirst([
            'conditions' => 'name = :name:',
            'bind' => ['name' => 'Unit Agent Unjoined'],
        ]));
        $this->assertEmpty(Membership::findFirst([
            'conditions' => 'projectId = :projectId:',
            'bind' => ['projectId' => self::PROJECT_ID],
        ]), 'The membership written before the failure is rolled back too');
        $this->assertFalse($called, 'Nothing is announced for a create that rolled back');
    }

    public function testCreateMakesAnAgentUserAndItsAgentRow(): void
    {
        $agent = (new AgentLifecycle())->create([
            'workspaceId' => AgentTestFixtures::WORKSPACE_ID,
            'name' => 'Unit Agent',
            'email' => 'unit-agent-create@gaia.test',
            'purpose' => 'Writes code',
            'sponsorId' => self::SPONSOR_ID,
            'modelConfig' => ['simple' => 'sonnet', 'complex' => 'opus'],
            'maxTurns' => 40,
            'permissionMode' => 'acceptEdits',
            'userId' => 'ignored-user-id',
        ]);

        $stored = Agent::findFirstById($agent->id);
        $this->assertNotFalse($stored);
        $this->assertSame('Unit Agent', $stored->name);
        $this->assertSame(self::SPONSOR_ID, $stored->sponsorId);
        $this->assertSame(['simple' => 'sonnet', 'complex' => 'opus'], json_decode($stored->modelConfig, true));
        $this->assertNotSame('ignored-user-id', $stored->userId);

        $user = User::findFirstById($stored->userId);
        $this->assertNotFalse($user);
        $this->assertTrue($user->isAgent());
        $this->assertSame('Unit Agent', $user->name);
        $this->assertSame('unit-agent-create@gaia.test', $user->email);
        $this->assertSame(AgentLifecycle::DEFAULT_ACCOUNT_STATUS, $user->accountStatus);
        $this->assertNotEmpty($user->password);
        $this->assertFalse(password_verify('', $user->password), 'An agent user has no usable password');
    }

    public function testCreateRollsBackTheUserWhenTheAgentIsInvalid(): void
    {
        try {
            (new AgentLifecycle())->create([
                'workspaceId' => AgentTestFixtures::WORKSPACE_ID,
                'name' => 'Unit Agent Bad Config',
                'email' => 'unit-agent-bad-config@gaia.test',
                'modelConfig' => 'not json',
            ]);
            $this->fail('An invalid modelConfig must be rejected');
        } catch (\Gaia\Exception\Permission $e) {
            $this->assertSame('modelConfig must be a JSON object', $e->getMessage());
        }

        $this->assertNull(User::findFirstByEmail('unit-agent-bad-config@gaia.test'));
    }

    public function testCreateRejectsATakenEmail(): void
    {
        $this->expectException(\Gaia\Exception\Permission::class);
        $this->expectExceptionMessage('A user with this email already exists.');

        (new AgentLifecycle())->create(['workspaceId' => AgentTestFixtures::WORKSPACE_ID, 'name' => 'Unit Agent Taken', 'email' => 'agent-sponsor@gaia.test']);
    }

    public function testCreateRejectsAnUnknownSponsor(): void
    {
        $this->expectException(\Gaia\Exception\Permission::class);
        $this->expectExceptionMessage('The sponsor of an agent must be an existing user.');

        (new AgentLifecycle())->create([
            'workspaceId' => AgentTestFixtures::WORKSPACE_ID,
            'name' => 'Unit Agent Orphan',
            'email' => 'unit-agent-orphan@gaia.test',
            'sponsorId' => 'no-such-user',
        ]);
    }

    public function testCreateRejectsANonPositiveMaxTurns(): void
    {
        $this->expectException(\Gaia\Exception\Permission::class);
        $this->expectExceptionMessage('maxTurns must be a positive whole number');

        (new AgentLifecycle())->create([
            'workspaceId' => AgentTestFixtures::WORKSPACE_ID,
            'name' => 'Unit Agent Zero Turns',
            'email' => 'unit-agent-zero-turns@gaia.test',
            'maxTurns' => 0,
        ]);
    }

    public function testTheUserOfAnAgentCannotBeChanged(): void
    {
        $agent = (new AgentLifecycle())->create(['workspaceId' => AgentTestFixtures::WORKSPACE_ID, 'name' => 'Unit Agent Fixed', 'email' => 'unit-agent-fixed@gaia.test']);

        $stored = Agent::findFirstById($agent->id);
        $stored->userId = self::SPONSOR_ID;

        $this->assertFalse($stored->save());
    }

    public function testDeletingEitherRowDeletesTheOther(): void
    {
        $lifecycle = new AgentLifecycle();
        $agent = $lifecycle->create(['workspaceId' => AgentTestFixtures::WORKSPACE_ID, 'name' => 'Unit Agent Gone', 'email' => 'unit-agent-gone@gaia.test']);
        $userId = $agent->userId;

        $lifecycle->deleteAgentOfUser($userId);
        $this->assertNull(Agent::findForUser($userId));

        $lifecycle->deleteUser($userId);
        $this->assertSame(1, (int) User::findFirstById($userId)->deleted);
    }

    public function testSyncUserNameCopiesTheAgentName(): void
    {
        $lifecycle = new AgentLifecycle();
        $agent = $lifecycle->create(['workspaceId' => AgentTestFixtures::WORKSPACE_ID, 'name' => 'Unit Agent Old', 'email' => 'unit-agent-rename@gaia.test']);

        $agent->name = 'Unit Agent New';
        $lifecycle->syncUserName($agent);

        $this->assertSame('Unit Agent New', User::findFirstById($agent->userId)->name);
    }

    public function testUserEndpointsCreateOnlyHumans(): void
    {
        $policy = new AgentUserPolicy();
        $policy->assertCreatable(['name' => 'Person', 'type' => 'human']);
        $policy->assertCreatable(['name' => 'Person']);

        $this->expectException(\Gaia\Exception\Permission::class);
        $policy->assertCreatable(['name' => 'Fake agent', 'type' => 'Agent']);
    }

    public function testTheTypeOfAUserCannotChange(): void
    {
        $this->expectException(\Gaia\Exception\Permission::class);
        $this->expectExceptionMessage('The type of a user cannot be changed.');

        (new AgentUserPolicy())->assertUpdatable(User::findFirstById(self::SPONSOR_ID), ['type' => 'Agent']);
    }

    public function testAnAgentUserCannotGetAPassword(): void
    {
        $agent = (new AgentLifecycle())->create(['workspaceId' => AgentTestFixtures::WORKSPACE_ID, 'name' => 'Unit Agent Locked', 'email' => 'unit-agent-locked@gaia.test']);
        $policy = new AgentUserPolicy();

        $policy->assertUpdatable(User::findFirstById(self::SPONSOR_ID), ['password' => 'a-new-secret']);

        $this->expectException(\Gaia\Exception\Permission::class);
        $this->expectExceptionMessage('An agent user cannot have a password.');
        $policy->assertUpdatable(User::findFirstById($agent->userId), ['password' => 'a-new-secret']);
    }
}
