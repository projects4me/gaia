<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events;

use Gaia\Libraries\Conversations\ThreadRecords;

/**
 * Shared publisher for chat-room (direct and group thread) events. A chat room
 * is visible to its participants only, so its events never go to the project
 * scope: each one is published once per participant (Converser row) to
 * user:<userId>. A person who left the room has no live Converser row and so
 * gets nothing more. Fail-open like every live event.
 *
 * @class   ChatroomScopedLiveEvents
 * @package Gaia\MVC\REST\Controllers\Components\Events
 */
abstract class ChatroomScopedLiveEvents extends LiveEventsComponent
{
    /**
     * Chat-room fields included on chatroom.created.
     *
     * @var array
     */
    const ROOM_FIELDS = array(
        'subject',
        'roomType',
        'projectId',
        'issueId',
        'directUserId',
        'createdUser',
    );

    /**
     * Reads chat rooms and their participants.
     *
     * @var ThreadRecords
     */
    protected $records;

    /**
     * Creates the component with optional test doubles.
     *
     * @param  mixed $publisher Publisher used to POST envelopes.
     * @param  mixed $resolver  Resolver used when projectId is missing.
     * @param  mixed $records   Reader of chat rooms and their participants.
     * @method __construct
     * @return void
     */
    public function __construct($publisher = null, $resolver = null, $records = null)
    {
        parent::__construct($publisher, $resolver);
        $this->records = $records ?: new ThreadRecords();
    }

    /**
     * Publishes an event to each participant of the room. Fail-open.
     *
     * @param  string $eventName    Allowlisted chatroom event name.
     * @param  string $roomId       The chat room id.
     * @param  string $resourceType Resource type string.
     * @param  string $resourceId   Persisted resource id.
     * @param  array  $changes      Field values the client can apply.
     * @param  array  $meta         Extra envelope metadata.
     * @param  array  $knownUserIds Recipients known without the lookup (the
     *                              founders on create), so the publish doesn't
     *                              depend on ThreadParticipants running first.
     * @method publishToParticipants
     * @return void
     */
    protected function publishToParticipants(
        $eventName,
        $roomId,
        $resourceType,
        $resourceId,
        array $changes,
        array $meta,
        array $knownUserIds = array()
    ) {
        global $logger;

        try {
            $userIds = $this->records->participantIds($roomId);
        } catch (\Throwable $e) {
            if ($logger) {
                $logger->error('Live event participants lookup failed: ' . $e->getMessage());
            }
            return;
        }

        $userIds = array_values(array_unique(array_filter(
            array_map('strval', array_merge($knownUserIds, $userIds)),
            'strlen'
        )));
        foreach ($userIds as $userId) {
            $this->publishToUser($eventName, $userId, $resourceType, $resourceId, $changes, $meta);
            if ($this->hermesUnreachable()) {
                // Each POST can wait up to the publisher's timeout; stop the
                // fan-out so an unreachable Hermes doesn't slow the write N times.
                return;
            }
        }
    }

    /**
     * Whether the last publish failed to reach Hermes.
     *
     * @method hermesUnreachable
     * @return bool
     */
    protected function hermesUnreachable()
    {
        return !$this->publisher->wasDelivered();
    }

    /**
     * Publishes an event to one user's scope. Fail-open.
     *
     * @param  string $eventName    Allowlisted chatroom event name.
     * @param  string $userId       The user whose scope receives it.
     * @param  string $resourceType Resource type string.
     * @param  string $resourceId   Persisted resource id.
     * @param  array  $changes      Field values the client can apply.
     * @param  array  $meta         Extra envelope metadata.
     * @method publishToUser
     * @return void
     */
    protected function publishToUser($eventName, $userId, $resourceType, $resourceId, array $changes, array $meta)
    {
        if ($this->isBlank($userId)) {
            return;
        }

        $this->publish($eventName, null, $resourceType, $resourceId, $changes, $meta, 'user:' . (string) $userId);
    }

    /**
     * The room's project id, for the envelope meta (the scope is a user, so
     * clients use it to ignore other projects' rooms). Null when unknown.
     *
     * @param  string $roomId The chat room id.
     * @method roomProjectId
     * @return string|null
     */
    protected function roomProjectId($roomId)
    {
        $room = $this->findRoom($roomId);

        return ($room && !$this->isBlank($room['projectId'])) ? $room['projectId'] : null;
    }

    /**
     * Reads the chat room. Fail-open: a lookup error is logged and gives null.
     *
     * @param  string $roomId The chat room id.
     * @method findRoom
     * @return array|null
     */
    protected function findRoom($roomId)
    {
        global $logger;

        try {
            return $this->records->room($roomId);
        } catch (\Throwable $e) {
            if ($logger) {
                $logger->error('Live event room lookup failed: ' . $e->getMessage());
            }
            return null;
        }
    }
}
