<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Conversations;

use Gaia\Libraries\Conversations\ParticipantRules;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeThreadRecords.php';

/**
 * Unit tests for ParticipantRules over in-memory records.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ParticipantRulesTest extends TestCase
{
    /**
     * @var FakeThreadRecords
     */
    private $records;

    /**
     * @var ParticipantRules
     */
    private $rules;

    protected function setUp(): void
    {
        $this->records = FakeThreadRecords::withMembers(['p1' => ['u1', 'u2', 'u3']]);
        $this->records->rooms = [
            'direct' => $this->room('direct', 'direct', 'u2'),
            'group' => $this->room('group', 'group', null),
            'talk' => $this->room('talk', 'discussion', null),
        ];
        $this->rules = new ParticipantRules($this->records);
    }

    public function testGroupMemberIsAddedWithTheRoomsProject()
    {
        $result = $this->rules->checkAdd('group', 'u3');

        $this->assertNull($result['error']);
        $this->assertSame('p1', $result['projectId']);
    }

    public function testRefusals()
    {
        $this->records->participants[] = 'group|u2';

        $this->assertSame(ParticipantRules::ROOM_MISSING, $this->rules->checkAdd('gone', 'u1')['error']);
        $this->assertSame(ParticipantRules::NOT_A_THREAD, $this->rules->checkAdd('talk', 'u1')['error']);
        $this->assertSame(ParticipantRules::NOT_MEMBER, $this->rules->checkAdd('group', 'u9')['error']);
        $this->assertSame(ParticipantRules::DUPLICATE, $this->rules->checkAdd('group', 'u2')['error']);
    }

    public function testDirectRoomTakesOnlyItsPair()
    {
        $this->assertNull($this->rules->checkAdd('direct', 'u1')['error']);
        $this->assertNull($this->rules->checkAdd('direct', 'u2')['error']);
        $this->assertSame(ParticipantRules::DIRECT_FIXED, $this->rules->checkAdd('direct', 'u3')['error']);

        $this->records->participants[] = 'direct|u2';
        $this->assertSame(ParticipantRules::DUPLICATE, $this->rules->checkAdd('direct', 'u2')['error']);
    }

    public function testOnlyGroupParticipantsAreRemoved()
    {
        $this->assertSame(ParticipantRules::DIRECT_FIXED, $this->rules->checkRemove('direct'));
        $this->assertNull($this->rules->checkRemove('group'));
        // The room is gone: its rows may go too.
        $this->assertNull($this->rules->checkRemove('gone'));
    }

    public function testUpdateKeepsRoomAndUser()
    {
        $stored = ['conversationRoomId' => 'group', 'userId' => 'u2'];

        $this->assertNull($this->rules->checkUpdate($stored, $stored)['error']);
        foreach (['conversationRoomId' => 'talk', 'userId' => 'u3'] as $field => $value) {
            $result = $this->rules->checkUpdate($stored, array_merge($stored, [$field => $value]));
            $this->assertSame([ParticipantRules::IMMUTABLE, $field], [$result['error'], $result['field']]);
        }
    }

    /**
     * @param  string      $id
     * @param  string      $type
     * @param  string|null $directUserId
     * @return array
     */
    private function room($id, $type, $directUserId)
    {
        return [
            'id' => $id, 'roomType' => $type, 'projectId' => 'p1',
            'createdUser' => 'u1', 'directUserId' => (string) $directUserId,
        ];
    }
}
