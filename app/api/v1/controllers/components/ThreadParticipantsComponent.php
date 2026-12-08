<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Workflows\Actions\CreateModel;
use Gaia\Libraries\Conversations\ThreadRecords;
use Gaia\Libraries\Conversations\ThreadRoomRules;
use Phalcon\Events\Event;

/**
 * Adds the first participants of a new direct or group room: both people of
 * a direct room, the creator of a group (see {@see ThreadRoomRules::founders()}).
 * The room's checks have already made sure each of them is a project member.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\MVC\REST\Controllers\Components
 * @category Component
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ThreadParticipantsComponent
{
    /**
     * @var ThreadRecords
     */
    private $records;

    /**
     * @param ThreadRecords|null $records
     */
    public function __construct($records = null)
    {
        $this->records = $records ?: new ThreadRecords();
    }

    /**
     * @param  Event                                         $event
     * @param  \Gaia\Core\MVC\REST\Controllers\RestController $controller
     * @param  \Gaia\MVC\Models\Conversationroom             $model
     * @return void
     * @throws \Gaia\Exception\Exception When a participant can't be saved
     */
    public function afterCreate(Event $event, $controller, $model)
    {
        $roomId = (string) $model->id;
        $founders = ThreadRoomRules::founders(
            (string) $model->roomType,
            (string) $model->createdUser,
            $model->directUserId
        );
        foreach ($founders as $userId) {
            if ($this->records->hasParticipant($roomId, $userId)) {
                continue;
            }
            CreateModel::execute('Conversationparticipant', [
                'conversationRoomId' => $roomId,
                'userId' => $userId,
            ]);
        }
    }
}
