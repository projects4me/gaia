<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

use Gaia\Libraries\Security\GroupMembershipScope;
use PHPUnit\Framework\TestCase;

/**
 * The members-only group predicate of record scope (RBAC D-083), built from
 * ACL metadata alone.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests\Libraries\Security
 * @category Test
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class GroupMembershipScopeTest extends TestCase
{
    /**
     * @param  bool $members Whether the caller's scope on Room is Members
     * @return GroupMembershipScope
     */
    private function scope($members = true)
    {
        $meta = [
            'Room' => ['acl' => [
                'groups' => ['Project'],
                'groupKeys' => ['Project' => 'projectId'],
                'group' => true,
                'membership' => ['model' => 'Member', 'groupKey' => 'roomId', 'userKey' => 'userId'],
            ]],
            'Member' => ['acl' => ['groupKeys' => ['Room' => 'roomId']]],
            'Note' => ['acl' => ['groupKeys' => [
                'Project' => ['paths' => [['when' => ['relatedTo' => 'issues'], 'relatedModel' => 'Issue']]],
                'Room' => ['paths' => [['when' => ['relatedTo' => 'rooms'], 'localKey' => 'relatedId']]],
            ]]],
            'Like' => ['acl' => ['groupKeys' => ['Room' => ['paths' => [
                ['when' => ['relatedTo' => 'note'], 'relatedModel' => 'Note'],
            ]]]]],
            'Issue' => ['acl' => ['groupKeys' => ['Project' => 'projectId']]],
            'Loop' => ['acl' => ['groupKeys' => ['Room' => ['paths' => [['relatedModel' => 'Loop']]]]]],
        ];

        return new GroupMembershipScope(
            function ($model) use ($meta) {
                return isset($meta[$model]) ? $meta[$model] : [];
            },
            function ($group) use ($members) {
                return $group === 'Room' && $members;
            }
        );
    }

    public function testModelsOutsideAMembersOnlyGroupGetNoPredicate()
    {
        $scope = $this->scope();

        $this->assertNull($scope->visibleWhere('Issue', 'Issue'));
        $this->assertNull($scope->visibleWhere('Unknown', 'Unknown'));
        $this->assertNull($scope->visibleWhere('Loop', 'Loop'));
    }

    public function testGroupRowsAreLimitedToTheirMembers()
    {
        $where = $this->scope()->visibleWhere('Room', 'Room');

        $this->assertStringContainsString('Room.id IN (SELECT', $where);
        $this->assertStringContainsString('[Gaia\\MVC\\Models\\Member]', $where);
        $this->assertStringContainsString('.userId = :aclGroupUserId:', $where);
        $this->assertStringContainsString('.deleted = 0', $where);
    }

    public function testNoneHidesEveryGroupRow()
    {
        $this->assertSame('(1 = 0)', $this->scope(false)->visibleWhere('Room', 'Room'));
    }

    public function testAFieldGroupKeyFollowsTheGroupRow()
    {
        $where = $this->scope()->visibleWhere('Member', 'Member');

        $this->assertStringContainsString('Member.roomId IN (SELECT', $where);
        $this->assertStringContainsString('[Gaia\\MVC\\Models\\Room]', $where);
    }

    public function testAPathAppliesOnlyToRowsItsWhenMatches()
    {
        $scope = $this->scope();
        $where = $scope->visibleWhere('Note', 'Note');

        $this->assertStringContainsString('NOT (Note.relatedTo = :aclGroupValue0:', $where);
        $this->assertStringNotContainsString('Issue', $where);
        $this->assertSame('rooms', $scope->bind('u1')['aclGroupValue0']);
        $this->assertSame('u1', $scope->bind('u1')['aclGroupUserId']);
    }

    public function testNestedPathsAreFollowed()
    {
        $scope = $this->scope();
        $where = $scope->visibleWhere('Like', 'Like');

        $this->assertStringContainsString('[Gaia\\MVC\\Models\\Note]', $where);
        $this->assertStringContainsString('[Gaia\\MVC\\Models\\Room]', $where);
        $values = array_values(array_diff_key($scope->bind('u'), ['aclGroupUserId' => 1]));
        sort($values);
        $this->assertSame(['note', 'rooms'], $values);
    }

    public function testNoneLeavesRowsOutsideTheGroupVisible()
    {
        $where = $this->scope(false)->visibleWhere('Note', 'Note');

        // Only notes on a room are hidden; others pass the NOT (...) guard.
        $this->assertStringStartsWith('(NOT (Note.relatedTo = :aclGroupValue0:', $where);
        $this->assertStringContainsString('NOT (1 = 0)', $where);
    }

    public function testWriteTargetsNameTheGroupRowsAWriteLandsUnder()
    {
        $scope = $this->scope();

        $this->assertSame(
            [['model' => 'Room', 'id' => 'r1']],
            $scope->writeTargets('Member', ['roomId' => 'r1'])
        );
        $this->assertSame(
            [['model' => 'Room', 'id' => 'r1']],
            $scope->writeTargets('Note', ['relatedTo' => 'rooms', 'relatedId' => 'r1'])
        );
        $this->assertSame(
            [['model' => 'Note', 'id' => 'n1']],
            $scope->writeTargets('Like', ['relatedTo' => 'note', 'relatedId' => 'n1'])
        );
    }

    public function testWriteTargetsSkipPathsTheWriteDoesNotMatch()
    {
        $scope = $this->scope();

        $this->assertSame([], $scope->writeTargets('Note', ['relatedTo' => 'issues', 'relatedId' => 'i1']));
        $this->assertSame([], $scope->writeTargets('Note', ['relatedTo' => 'rooms']));
        $this->assertSame([], $scope->writeTargets('Member', []));
        $this->assertSame([], $scope->writeTargets('Issue', ['projectId' => 'p1']));
    }
}
