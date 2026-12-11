<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Conversations;

use Gaia\MVC\Models\Chatroom;
use Gaia\MVC\Models\Converser;
use Gaia\MVC\Models\Membership;

/**
 * Reads what the thread rules need from the stored chat rooms, conversers and
 * project memberships. Deleted rows are never returned.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Libraries\Conversations
 * @category Library
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ThreadRecords
{
    /**
     * A live room, or null.
     *
     * @param  string $roomId
     * @return array|null ['id', 'roomType', 'projectId', 'createdUser', 'directUserId', 'subject', 'issueId']
     */
    public function room($roomId)
    {
        $room = Chatroom::findFirst([
            'conditions' => 'id = :id: AND deleted = 0',
            'bind' => ['id' => (string) $roomId],
        ]);
        if (!$room) {
            return null;
        }

        return [
            'id' => (string) $room->id,
            'roomType' => (string) $room->roomType,
            'projectId' => (string) $room->projectId,
            'createdUser' => (string) $room->createdUser,
            'directUserId' => (string) $room->directUserId,
            'subject' => (string) $room->subject,
            'issueId' => (string) $room->issueId,
        ];
    }

    /**
     * @param  string $projectId
     * @param  string $userId
     * @return bool
     */
    public function isMember($projectId, $userId)
    {
        return Membership::findOf($projectId, $userId) !== null;
    }

    /**
     * The id of the live direct room of a pair in a project, or null.
     *
     * @param  string $projectId
     * @param  string $directKey
     * @return string|null
     */
    public function directRoomId($projectId, $directKey)
    {
        $room = Chatroom::findFirst([
            'conditions' => 'projectId = :projectId: AND directKey = :directKey: AND deleted = 0',
            'bind' => ['projectId' => (string) $projectId, 'directKey' => (string) $directKey],
        ]);

        return $room ? (string) $room->id : null;
    }

    /**
     * The user ids of the room's live participants (its Converser rows).
     *
     * @param  string $roomId
     * @return string[]
     */
    public function participantIds($roomId)
    {
        $rows = Converser::find([
            'conditions' => 'chatRoomId = :roomId: AND deleted = 0',
            'bind' => ['roomId' => (string) $roomId],
            'columns' => 'userId',
        ]);
        $userIds = [];
        foreach ($rows as $row) {
            $userIds[(string) $row->userId] = true;
        }

        return array_keys($userIds);
    }

    /**
     * Whether the user has a live participant row in the room.
     *
     * @param  string $roomId
     * @param  string $userId
     * @return bool
     */
    public function hasParticipant($roomId, $userId)
    {
        $row = Converser::findFirst([
            'conditions' => 'chatRoomId = :roomId: AND userId = :userId: AND deleted = 0',
            'bind' => ['roomId' => (string) $roomId, 'userId' => (string) $userId],
        ]);

        return (bool) $row;
    }
}
