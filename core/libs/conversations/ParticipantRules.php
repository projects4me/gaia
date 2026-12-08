<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Conversations;

/**
 * The rules of a conversation participant. A participant belongs to a live
 * direct or group room, is a member of the room's project and is listed
 * once. A direct room's participants are its two people, added when it is
 * created, and are never removed. Callers adding a participant take the lock
 * on {@see lockName()} first, so two adds of the same person cannot both pass.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Libraries\Conversations
 * @category Library
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ParticipantRules
{
    const ROOM_MISSING = 'The thread does not exist.';
    const NOT_A_THREAD = 'Only direct and group threads have participants.';
    const NOT_MEMBER = 'A participant must be a member of the project.';
    const DUPLICATE = 'This person is already a participant of the thread.';
    const DIRECT_FIXED = 'A direct thread\'s participants can\'t be added or removed.';
    const IMMUTABLE = 'A participant\'s thread and user can\'t be changed.';

    /** Fields a participant keeps from its create. */
    const IMMUTABLE_FIELDS = ['conversationRoomId', 'userId'];

    /**
     * @var ThreadRecords
     */
    private $records;

    /**
     * @param ThreadRecords $records
     */
    public function __construct(ThreadRecords $records)
    {
        $this->records = $records;
    }

    /**
     * The advisory lock name that serialises participant adds of a room.
     *
     * @param  string $roomId
     * @return string
     */
    public static function lockName($roomId)
    {
        return 'conversationparticipant.room:' . $roomId;
    }

    /**
     * Check a new participant; the result carries the room's project.
     *
     * @param  string $roomId
     * @param  string $userId
     * @return array ['error' => string|null, 'field' => string|null, 'projectId' => string|null]
     */
    public function checkAdd($roomId, $userId)
    {
        $userId = (string) $userId;
        $room = $this->records->room($roomId);
        if ($room === null) {
            return $this->refused(self::ROOM_MISSING, 'conversationRoomId');
        }
        if (!in_array($room['roomType'], ThreadRoomRules::THREAD_TYPES, true)) {
            return $this->refused(self::NOT_A_THREAD, 'conversationRoomId');
        }
        if (!$this->records->isMember($room['projectId'], $userId)) {
            return $this->refused(self::NOT_MEMBER, 'userId');
        }
        if ($room['roomType'] === ThreadRoomRules::DIRECT
            && !in_array($userId, [$room['createdUser'], $room['directUserId']], true)
        ) {
            return $this->refused(self::DIRECT_FIXED, 'conversationRoomId');
        }
        if ($this->records->hasParticipant($room['id'], $userId)) {
            return $this->refused(self::DUPLICATE, 'userId');
        }

        return ['error' => null, 'field' => null, 'projectId' => $room['projectId']];
    }

    /**
     * Check the removal of a participant from its room.
     *
     * @param  string $roomId
     * @return string|null The error, or null when it may be removed
     */
    public function checkRemove($roomId)
    {
        $room = $this->records->room($roomId);
        if ($room !== null && $room['roomType'] === ThreadRoomRules::DIRECT) {
            return self::DIRECT_FIXED;
        }

        return null;
    }

    /**
     * Check a change to a stored participant.
     *
     * @param  array $stored
     * @param  array $changed
     * @return array ['error' => string|null, 'field' => string|null]
     */
    public function checkUpdate(array $stored, array $changed)
    {
        foreach (self::IMMUTABLE_FIELDS as $field) {
            if ((string) ($stored[$field] ?? '') !== (string) ($changed[$field] ?? '')) {
                return ['error' => self::IMMUTABLE, 'field' => $field];
            }
        }

        return ['error' => null, 'field' => null];
    }

    /**
     * @param  string $error
     * @param  string $field
     * @return array
     */
    private function refused($error, $field)
    {
        return ['error' => $error, 'field' => $field, 'projectId' => null];
    }
}
