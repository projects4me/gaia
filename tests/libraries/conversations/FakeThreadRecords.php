<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Conversations;

use Gaia\Libraries\Conversations\ThreadRecords;

/**
 * In-memory rooms, memberships and participants for the thread rules tests.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class FakeThreadRecords extends ThreadRecords
{
    /**
     * @var array roomId => room
     */
    public $rooms = [];

    /**
     * @var string[] "projectId|userId"
     */
    public $members = [];

    /**
     * @var string[] "roomId|userId"
     */
    public $participants = [];

    /**
     * @param  array $members projectId => userIds
     * @return self
     */
    public static function withMembers(array $members)
    {
        $records = new self();
        foreach ($members as $projectId => $userIds) {
            foreach ($userIds as $userId) {
                $records->members[] = $projectId . '|' . $userId;
            }
        }

        return $records;
    }

    public function room($roomId)
    {
        return $this->rooms[$roomId] ?? null;
    }

    public function isMember($projectId, $userId)
    {
        return in_array($projectId . '|' . $userId, $this->members, true);
    }

    public function directRoomId($projectId, $directKey)
    {
        foreach ($this->rooms as $room) {
            if ($room['projectId'] === $projectId && ($room['directKey'] ?? null) === $directKey) {
                return $room['id'];
            }
        }

        return null;
    }

    public function hasParticipant($roomId, $userId)
    {
        return in_array($roomId . '|' . $userId, $this->participants, true);
    }
}
