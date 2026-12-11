<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events;

use Gaia\MVC\REST\Controllers\Components\Events\Support\EventNames;
use Phalcon\Events\Event;

/**
 * This component publishes chatroom.created to a person added to a chat room
 * (a new group member), on their own user scope only, so the room appears in
 * their list. A room's founders are added by ThreadParticipants without this
 * controller, and get chatroom.created from ChatroomLiveEventsComponent.
 *
 * @class   ConverserLiveEventsComponent
 * @package Gaia\MVC\REST\Controllers\Components\Events
 */
class ConverserLiveEventsComponent extends ChatroomScopedLiveEvents
{
    /**
     * Publishes chatroom.created to the new participant after a successful persist.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The persisted converser.
     * @method afterCreate
     * @return void
     */
    public function afterCreate(Event $event, $controller, $model)
    {
        $roomId = isset($model->chatRoomId) ? (string) $model->chatRoomId : '';
        $userId = isset($model->userId) ? (string) $model->userId : '';
        if ($roomId === '' || $userId === '') {
            return;
        }

        $room = $this->findRoom($roomId);
        if (!$room) {
            return;
        }

        $this->publishToUser(
            EventNames::CHATROOM_CREATED,
            $userId,
            'chatroom',
            $roomId,
            $this->pick(self::ROOM_FIELDS, $room),
            array(
                'projectId' => $room['projectId'],
                'roomType' => $room['roomType'],
            )
        );
    }
}
