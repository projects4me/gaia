<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events;

use Gaia\MVC\REST\Controllers\Components\Events\Support\EventNames;
use Phalcon\Events\Event;

/**
 * This component publishes chat-room comment create, update and delete events
 * to each participant's user scope. Comments on anything but a chat room are
 * ignored (conversation rooms have ConversationCommentLiveEventsComponent).
 *
 * @class   ChatroomCommentLiveEventsComponent
 * @package Gaia\MVC\REST\Controllers\Components\Events
 */
class ChatroomCommentLiveEventsComponent extends ChatroomScopedLiveEvents
{
    /**
     * Comment fields included on chat-room comment envelopes.
     *
     * @var array
     */
    const COMMENT_FIELDS = array(
        'comment',
        'relatedTo',
        'relatedId',
        'createdUser',
        'createdUserName',
        'dateCreated',
        'dateModified',
    );

    /**
     * Publishes chatroom.comment.created after a successful persist.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The persisted comment.
     * @method afterCreate
     * @return void
     */
    public function afterCreate(Event $event, $controller, $model)
    {
        $this->publishCommentEvent(EventNames::CHATROOM_COMMENT_CREATED, $model, $this->pick(self::COMMENT_FIELDS, $model));
    }

    /**
     * Publishes chatroom.comment.updated from the comment audit diff.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The persisted comment.
     * @method afterUpdate
     * @return void
     */
    public function afterUpdate(Event $event, $controller, $model)
    {
        $changes = $this->changesFromAudit($model, self::COMMENT_FIELDS);
        if (empty($changes)) {
            return;
        }

        $this->publishCommentEvent(EventNames::CHATROOM_COMMENT_UPDATED, $model, $changes);
    }

    /**
     * Publishes chatroom.comment.deleted after a successful delete.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The deleted comment.
     * @method afterDelete
     * @return void
     */
    public function afterDelete(Event $event, $controller, $model)
    {
        $this->publishCommentEvent(
            EventNames::CHATROOM_COMMENT_DELETED,
            $model,
            array(
                'relatedTo' => isset($model->relatedTo) ? $model->relatedTo : null,
                'relatedId' => isset($model->relatedId) ? $model->relatedId : null,
            )
        );
    }

    /**
     * Publishes a chat-room comment event to the room's participants.
     *
     * @param  string $eventName Allowlisted comment event name.
     * @param  mixed  $model     The comment model.
     * @param  array  $changes   Field values the client can apply.
     * @method publishCommentEvent
     * @return void
     */
    protected function publishCommentEvent($eventName, $model, array $changes)
    {
        if (!$this->isChatroomRelated($model)) {
            return;
        }

        $id = $this->modelId($model);
        $roomId = isset($model->relatedId) ? (string) $model->relatedId : '';
        if ($id === null || $roomId === '') {
            return;
        }

        $this->publishToParticipants(
            $eventName,
            $roomId,
            'comment',
            $id,
            $changes,
            array(
                'chatRoomId' => $roomId,
                'relatedId' => $roomId,
                'projectId' => $this->roomProjectId($roomId),
            )
        );
    }

    /**
     * Returns true when the comment belongs to a chat room.
     *
     * @param  mixed $model The comment model.
     * @method isChatroomRelated
     * @return bool
     */
    protected function isChatroomRelated($model)
    {
        $relatedTo = isset($model->relatedTo) ? strtolower((string) $model->relatedTo) : '';
        return $relatedTo === 'chatrooms';
    }
}
