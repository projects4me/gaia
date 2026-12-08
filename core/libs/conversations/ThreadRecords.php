<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Conversations;

use Gaia\MVC\Models\Conversationparticipant;
use Gaia\MVC\Models\Conversationroom;
use Gaia\MVC\Models\Membership;

/**
 * Reads what the thread rules need from the stored rooms, participants and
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
     * @return array|null ['id', 'roomType', 'projectId', 'createdUser', 'directUserId']
     */
    public function room($roomId)
    {
        $room = Conversationroom::findFirst([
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
        $room = Conversationroom::findFirst([
            'conditions' => 'projectId = :projectId: AND directKey = :directKey: AND deleted = 0',
            'bind' => ['projectId' => (string) $projectId, 'directKey' => (string) $directKey],
        ]);

        return $room ? (string) $room->id : null;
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
        $row = Conversationparticipant::findFirst([
            'conditions' => 'conversationRoomId = :roomId: AND userId = :userId: AND deleted = 0',
            'bind' => ['roomId' => (string) $roomId, 'userId' => (string) $userId],
        ]);

        return (bool) $row;
    }
}
