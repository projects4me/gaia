<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Conversations;

use Gaia\Libraries\Conversations\ThreadRoomRules;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeThreadRecords.php';

/**
 * Unit tests for ThreadRoomRules over in-memory records.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ThreadRoomRulesTest extends TestCase
{
    /**
     * @var FakeThreadRecords
     */
    private $records;

    /**
     * @var ThreadRoomRules
     */
    private $rules;

    protected function setUp(): void
    {
        $this->records = FakeThreadRecords::withMembers(['p1' => ['u1', 'u2']]);
        $this->rules = new ThreadRoomRules($this->records);
    }

    public function testDirectKeySortsThePair()
    {
        $this->assertSame('a:b', ThreadRoomRules::directKey('b', 'a'));
        $this->assertSame('a:b', ThreadRoomRules::directKey('a', 'b'));
    }

    public function testDirectRoomPassesWithItsKey()
    {
        $result = $this->rules->checkCreate($this->direct('u2'), 'u1');

        $this->assertNull($result['error']);
        $this->assertSame('u1:u2', $result['directKey']);
    }

    public function testDirectRoomRefusesASubject()
    {
        $result = $this->rules->checkCreate($this->direct('u2', 'Hi'), 'u1');

        $this->assertSame(ThreadRoomRules::SUBJECT_ON_DIRECT, $result['error']);
        $this->assertSame('subject', $result['field']);
    }

    public function testDirectRoomNeedsTheOtherPerson()
    {
        $this->assertSame(
            ThreadRoomRules::DIRECT_USER_REQUIRED,
            $this->rules->checkCreate($this->direct(''), 'u1')['error']
        );
    }

    public function testDirectRoomIsNotWithYourself()
    {
        $this->assertSame(ThreadRoomRules::DIRECT_SELF, $this->rules->checkCreate($this->direct('u1'), 'u1')['error']);
    }

    public function testDirectRoomNeedsMembers()
    {
        $this->assertSame(
            ThreadRoomRules::DIRECT_USER_NOT_MEMBER,
            $this->rules->checkCreate($this->direct('u3'), 'u1')['error']
        );
        $this->assertSame(
            ThreadRoomRules::CREATOR_NOT_MEMBER,
            $this->rules->checkCreate($this->direct('u1'), 'u9')['error']
        );
    }

    public function testSecondDirectRoomOfAPairNamesTheFirst()
    {
        $this->records->rooms['r1'] = ['id' => 'r1', 'projectId' => 'p1', 'directKey' => 'u1:u2'];

        // Either person starting it finds the same room.
        $this->assertSame(ThreadRoomRules::DIRECT_EXISTS . 'r1', $this->rules->checkCreate($this->direct('u2'), 'u1')['error']);
        $this->assertSame(ThreadRoomRules::DIRECT_EXISTS . 'r1', $this->rules->checkCreate($this->direct('u1'), 'u2')['error']);
    }

    public function testOnlyDirectAndGroupRoomsAreChatRooms()
    {
        foreach (['discussion', 'vote', '', 'other'] as $type) {
            $room = ['roomType' => $type, 'subject' => 'S', 'projectId' => 'p1'];
            $result = $this->rules->checkCreate($room, 'u1');
            $this->assertSame([ThreadRoomRules::ROOM_TYPE_INVALID, 'roomType'], [$result['error'], $result['field']], $type);
        }
    }

    public function testGroupNeedsASubjectAndNoDirectUser()
    {
        $room = ['roomType' => 'group', 'subject' => ' ', 'projectId' => 'p1'];
        $this->assertSame(ThreadRoomRules::SUBJECT_REQUIRED, $this->rules->checkCreate($room, 'u1')['error']);

        $room = ['roomType' => 'group', 'subject' => 'S', 'projectId' => 'p1', 'directUserId' => 'u2'];
        $this->assertSame(ThreadRoomRules::DIRECT_USER_ON_OTHER, $this->rules->checkCreate($room, 'u1')['error']);

        $room = ['roomType' => 'group', 'subject' => 'S', 'projectId' => 'p1'];
        $result = $this->rules->checkCreate($room, 'u1');
        $this->assertNull($result['error']);
        $this->assertNull($result['directKey']);
    }

    public function testGroupNeedsAMemberCreator()
    {
        $this->assertSame(
            ThreadRoomRules::CREATOR_NOT_MEMBER,
            $this->rules->checkCreate(['roomType' => 'group', 'subject' => 'S', 'projectId' => 'p1'], 'u9')['error']
        );
    }

    public function testUpdateKeepsTypeAndDirectUser()
    {
        $stored = ['roomType' => 'direct', 'directUserId' => 'u2', 'subject' => ''];

        $result = $this->rules->checkUpdate($stored, array_merge($stored, ['roomType' => 'group']));
        $this->assertSame([ThreadRoomRules::IMMUTABLE, 'roomType'], [$result['error'], $result['field']]);

        $result = $this->rules->checkUpdate($stored, array_merge($stored, ['directUserId' => 'u3']));
        $this->assertSame([ThreadRoomRules::IMMUTABLE, 'directUserId'], [$result['error'], $result['field']]);

        $result = $this->rules->checkUpdate($stored, array_merge($stored, ['subject' => 'Hi']));
        $this->assertSame(ThreadRoomRules::SUBJECT_ON_DIRECT, $result['error']);

        $this->assertNull($this->rules->checkUpdate($stored, $stored)['error']);
    }

    public function testUpdateChecksOnlyAnEditedSubject()
    {
        // A group stored without a subject can still be saved unchanged.
        $stored = ['roomType' => 'group', 'directUserId' => null, 'subject' => ''];
        $this->assertNull($this->rules->checkUpdate($stored, $stored)['error']);

        $stored['subject'] = 'S';
        $this->assertSame(
            ThreadRoomRules::SUBJECT_REQUIRED,
            $this->rules->checkUpdate($stored, array_merge($stored, ['subject' => '']))['error']
        );
    }

    public function testFounders()
    {
        $this->assertSame(['u1', 'u2'], ThreadRoomRules::founders('direct', 'u1', 'u2'));
        $this->assertSame(['u1'], ThreadRoomRules::founders('group', 'u1', null));
        $this->assertSame([], ThreadRoomRules::founders('discussion', 'u1', null));
    }

    /**
     * @param  string $directUserId
     * @param  string $subject
     * @return array
     */
    private function direct($directUserId, $subject = '')
    {
        return ['roomType' => 'direct', 'subject' => $subject, 'projectId' => 'p1', 'directUserId' => $directUserId];
    }
}
