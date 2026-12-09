<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Conversations;

/**
 * The rules of a chat room (Chatroom), a direct or a group thread of a
 * project. A group needs a subject. A direct room has no subject and names the other person
 * (directUserId), a member of the project who is not its creator; there is
 * one live direct room per pair in a project, keyed by directKey. The type
 * and the other person never change after create. Callers creating a direct
 * room take the lock on {@see lockName()} first, so two creates for the same
 * pair cannot both pass.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Libraries\Conversations
 * @category Library
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ThreadRoomRules
{
    const DIRECT = 'direct';
    const GROUP = 'group';

    /** The room types a Chatroom may have. */
    const THREAD_TYPES = [self::DIRECT, self::GROUP];

    const ROOM_TYPE_INVALID = 'A chat room is a direct or a group thread (roomType direct or group).';
    const SUBJECT_REQUIRED = 'A thread needs a subject.';
    const SUBJECT_ON_DIRECT = 'A direct thread has no subject.';
    const DIRECT_USER_REQUIRED = 'A direct thread needs the other person (directUserId).';
    const DIRECT_USER_ON_OTHER = 'Only a direct thread names a directUserId.';
    const DIRECT_SELF = 'A direct thread is with someone else, not with yourself.';
    const DIRECT_USER_NOT_MEMBER = 'The other person of a direct thread must be a member of the project.';
    const CREATOR_NOT_MEMBER = 'Only a member of the project can start a direct or group thread.';
    const DIRECT_EXISTS = 'A direct thread with this person already exists in the project: ';
    const IMMUTABLE = 'A thread\'s type and the other person of a direct thread can\'t be changed.';

    /** Fields a room keeps from its create. */
    const IMMUTABLE_FIELDS = ['roomType', 'directUserId'];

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
     * The directKey of a pair: the two ids sorted and joined with ':'.
     *
     * @param  string $userId
     * @param  string $otherUserId
     * @return string
     */
    public static function directKey($userId, $otherUserId)
    {
        $ids = [(string) $userId, (string) $otherUserId];
        sort($ids, SORT_STRING);

        return implode(':', $ids);
    }

    /**
     * The advisory lock name that serialises direct-room creates of a pair.
     *
     * @param  string $projectId
     * @param  string $directKey
     * @return string
     */
    public static function lockName($projectId, $directKey)
    {
        return 'chatroom.direct:' . $projectId . ':' . $directKey;
    }

    /**
     * The users added as participants when a room is created: both people
     * of a direct room, the creator of a group, nobody otherwise.
     *
     * @param  string      $roomType
     * @param  string      $createdUser
     * @param  string|null $directUserId
     * @return string[]
     */
    public static function founders($roomType, $createdUser, $directUserId)
    {
        if ($roomType === self::DIRECT) {
            return [(string) $createdUser, (string) $directUserId];
        }
        if ($roomType === self::GROUP) {
            return [(string) $createdUser];
        }

        return [];
    }

    /**
     * Check a new room. For a direct room the result carries its directKey.
     *
     * @param  array  $room      roomType, subject, projectId, directUserId
     * @param  string $creatorId
     * @return array ['error' => string|null, 'field' => string|null, 'directKey' => string|null]
     */
    public function checkCreate(array $room, $creatorId)
    {
        $type = (string) ($room['roomType'] ?? '');
        $projectId = (string) ($room['projectId'] ?? '');
        $directUserId = (string) ($room['directUserId'] ?? '');
        $creatorId = (string) $creatorId;

        if (!in_array($type, self::THREAD_TYPES, true)) {
            return $this->refused(self::ROOM_TYPE_INVALID, 'roomType');
        }

        $subjectError = $this->subjectError($type, $room['subject'] ?? null);
        if ($subjectError !== null) {
            return $this->refused($subjectError, 'subject');
        }

        if ($type === self::GROUP) {
            if ($directUserId !== '') {
                return $this->refused(self::DIRECT_USER_ON_OTHER, 'directUserId');
            }
            if (!$this->records->isMember($projectId, $creatorId)) {
                return $this->refused(self::CREATOR_NOT_MEMBER, 'projectId');
            }

            return ['error' => null, 'field' => null, 'directKey' => null];
        }

        if ($directUserId === '') {
            return $this->refused(self::DIRECT_USER_REQUIRED, 'directUserId');
        }
        if ($directUserId === $creatorId) {
            return $this->refused(self::DIRECT_SELF, 'directUserId');
        }
        if (!$this->records->isMember($projectId, $creatorId)) {
            return $this->refused(self::CREATOR_NOT_MEMBER, 'projectId');
        }
        if (!$this->records->isMember($projectId, $directUserId)) {
            return $this->refused(self::DIRECT_USER_NOT_MEMBER, 'directUserId');
        }

        $directKey = self::directKey($creatorId, $directUserId);
        $existingId = $this->records->directRoomId($projectId, $directKey);
        if ($existingId !== null) {
            return $this->refused(self::DIRECT_EXISTS . $existingId, 'directUserId');
        }

        return ['error' => null, 'field' => null, 'directKey' => $directKey];
    }

    /**
     * Check a change to a stored room.
     *
     * @param  array $stored  The room as stored (snapshot)
     * @param  array $changed The room as it would be saved
     * @return array ['error' => string|null, 'field' => string|null]
     */
    public function checkUpdate(array $stored, array $changed)
    {
        foreach (self::IMMUTABLE_FIELDS as $field) {
            if ((string) ($stored[$field] ?? '') !== (string) ($changed[$field] ?? '')) {
                return ['error' => self::IMMUTABLE, 'field' => $field];
            }
        }

        // Rooms stored before these rules keep whatever subject they have
        // until it is edited.
        $subject = $changed['subject'] ?? null;
        if ((string) ($stored['subject'] ?? '') !== (string) $subject) {
            $error = $this->subjectError((string) ($stored['roomType'] ?? ''), $subject);
            if ($error !== null) {
                return ['error' => $error, 'field' => 'subject'];
            }
        }

        return ['error' => null, 'field' => null];
    }

    /**
     * @param  string      $type
     * @param  string|null $subject
     * @return string|null
     */
    private function subjectError($type, $subject)
    {
        $empty = trim((string) $subject) === '';
        if ($type === self::DIRECT) {
            return $empty ? null : self::SUBJECT_ON_DIRECT;
        }

        return $empty ? self::SUBJECT_REQUIRED : null;
    }

    /**
     * @param  string $error
     * @param  string $field
     * @return array
     */
    private function refused($error, $field)
    {
        return ['error' => $error, 'field' => $field, 'directKey' => null];
    }
}
