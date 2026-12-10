<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events;

use Gaia\Libraries\Conversations\ThreadRoomRules;
use Gaia\MVC\REST\Controllers\Components\Events\Support\EventNames;
use Phalcon\Events\Event;

/**
 * This component publishes chat-room (direct and group thread) create and
 * update events to each participant's user scope. chatroom.created also goes
 * to the room's founders taken from the model, so it reaches them whether or
 * not ThreadParticipants has created their Converser rows yet.
 *
 * @class   ChatroomLiveEventsComponent
 * @package Gaia\MVC\REST\Controllers\Components\Events
 */
class ChatroomLiveEventsComponent extends ChatroomScopedLiveEvents
{
    /**
     * Chat-room fields a participant may see change.
     *
     * @var array
     */
    const UPDATED_FIELDS = array(
        'subject',
        'issueId',
    );

    /**
     * Publishes chatroom.created to each participant after a successful persist.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The persisted chat room.
     * @method afterCreate
     * @return void
     */
    public function afterCreate(Event $event, $controller, $model)
    {
        $id = $this->modelId($model);
        if ($id === null) {
            return;
        }

        $this->publishToParticipants(
            EventNames::CHATROOM_CREATED,
            $id,
            'chatroom',
            $id,
            $this->pick(self::ROOM_FIELDS, $model),
            $this->meta($model),
            $this->founders($model)
        );
    }

    /**
     * The room's founders, from the model (see ThreadRoomRules::founders()).
     *
     * @param  mixed $model The chat room.
     * @method founders
     * @return array
     */
    protected function founders($model)
    {
        return ThreadRoomRules::founders(
            isset($model->roomType) ? $model->roomType : null,
            isset($model->createdUser) ? (string) $model->createdUser : '',
            isset($model->directUserId) ? $model->directUserId : null
        );
    }

    /**
     * Publishes chatroom.updated to each participant when a visible field changed.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The persisted chat room.
     * @method afterUpdate
     * @return void
     */
    public function afterUpdate(Event $event, $controller, $model)
    {
        $id = $this->modelId($model);
        $changes = $this->changesFromAudit($model, self::UPDATED_FIELDS);
        if ($id === null || empty($changes)) {
            return;
        }

        $this->publishToParticipants(EventNames::CHATROOM_UPDATED, $id, 'chatroom', $id, $changes, $this->meta($model));
    }

    /**
     * The envelope meta: the room's project and type.
     *
     * @param  mixed $model The chat room.
     * @method meta
     * @return array
     */
    protected function meta($model)
    {
        return array(
            'projectId' => isset($model->projectId) ? $model->projectId : null,
            'roomType' => isset($model->roomType) ? $model->roomType : null,
        );
    }
}
