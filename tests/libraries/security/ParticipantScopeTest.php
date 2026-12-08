<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Security;

use Gaia\Libraries\Security\ParticipantScope;
use PHPUnit\Framework\TestCase;

/**
 * The participant predicate of record scope (RBAC D-083), built from ACL
 * metadata alone.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests\Libraries\Security
 * @category Test
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ParticipantScopeTest extends TestCase
{
    /**
     * @return ParticipantScope
     */
    private function scope()
    {
        $meta = [
            'Room' => ['acl' => ['participants' => [
                'field' => 'roomType',
                'values' => ['direct', 'group'],
                'model' => 'Member',
                'roomKey' => 'roomId',
                'userKey' => 'userId',
            ]]],
            'Note' => ['acl' => ['groupKeys' => ['Project' => ['paths' => [
                ['when' => ['relatedTo' => 'issues'], 'relatedModel' => 'Issue', 'projectField' => 'projectId'],
                ['when' => ['relatedTo' => 'rooms'], 'relatedModel' => 'Room', 'projectField' => 'projectId'],
            ]]]]],
            'Like' => ['acl' => ['participantPaths' => [
                ['when' => ['relatedTo' => 'note'], 'relatedModel' => 'Note'],
            ]]],
            'Member' => ['acl' => ['references' => [
                'roomId' => ['relatedModel' => 'Room', 'relatedKey' => 'id', 'projectField' => 'projectId'],
            ]]],
            'Issue' => ['acl' => ['groupKeys' => ['Project' => 'projectId']]],
            'Loop' => ['acl' => ['participantPaths' => [['relatedModel' => 'Loop']]]],
        ];

        return new ParticipantScope(function ($model) use ($meta) {
            return isset($meta[$model]) ? $meta[$model] : [];
        });
    }

    public function testModelsOutsideTheRuleGetNoPredicate()
    {
        $scope = $this->scope();

        $this->assertNull($scope->visibleWhere('Issue', 'Issue'));
        $this->assertNull($scope->visibleWhere('Unknown', 'Unknown'));
        $this->assertNull($scope->visibleWhere('Loop', 'Loop'));
    }

    public function testRoomIsVisibleWhenNotParticipantOnlyOrTheUserIsAParticipant()
    {
        $where = $this->scope()->visibleWhere('Room', 'Room');

        $this->assertStringContainsString("Room.roomType NOT IN ('direct', 'group')", $where);
        $this->assertStringContainsString('OR Room.id IN (SELECT ParticipantMember1.roomId', $where);
        $this->assertStringContainsString('ParticipantMember1.userId = :aclParticipantUserId:', $where);
        $this->assertStringContainsString('ParticipantMember1.deleted = 0', $where);
    }

    public function testRowsUnderARoomFollowTheirPathOnly()
    {
        $where = $this->scope()->visibleWhere('Note', 'Note');

        $this->assertStringContainsString("NOT (Note.relatedTo = 'rooms' AND Note.relatedId IS NOT NULL", $where);
        $this->assertStringContainsString('[Gaia\\MVC\\Models\\Room] AS ParticipantRoom1 WHERE NOT', $where);
        $this->assertStringNotContainsString("'issues'", $where);
    }

    public function testReferencesAndParticipantPathsCascade()
    {
        $scope = $this->scope();

        $member = $scope->visibleWhere('Member', 'participants');
        $this->assertStringContainsString('NOT (participants.roomId IS NOT NULL AND participants.roomId IN', $member);

        $like = $scope->visibleWhere('Like', 'Like');
        $this->assertStringContainsString("Like.relatedTo = 'note'", $like);
        $this->assertStringContainsString('[Gaia\\MVC\\Models\\Room]', $like);
    }

    public function testBindCarriesTheUser()
    {
        $this->assertSame(['aclParticipantUserId' => 'u1'], $this->scope()->bind('u1'));
        $this->assertSame(['aclParticipantUserId' => ''], $this->scope()->bind(null));
    }
}
