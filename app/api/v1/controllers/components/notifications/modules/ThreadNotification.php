<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Notifications\Modules;

use Gaia\MVC\Models\Chatroom;
use Gaia\MVC\Models\Project;
use Gaia\MVC\REST\Controllers\Components\Notifications\Services\RecipientService;
use Gaia\Workflows\Actions\CreateModel;

/**
 * Thread Notification Module - tells people that a private thread (direct or group
 * chat room) exists for them: the other person of a new direct room, and anyone
 * added to a group. The creator's own row and the actor are never notified.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\MVC\REST\Controllers\Components\Notifications\Modules
 * @category Notifications
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ThreadNotification implements NotificationModuleInterface
{
    /**
     * @var RecipientService
     */
    protected $recipientService;

    /**
     * @param RecipientService $recipientService Service for managing notification recipients
     */
    public function __construct(RecipientService $recipientService)
    {
        $this->recipientService = $recipientService;
    }

    /**
     * A new direct room notifies the other person; a new converser of a group
     * room notifies that person. Other models and rooms are ignored.
     *
     * @param  object $model The Chatroom or Converser that was created
     * @return object|null The notification, or null when nobody is to be told
     * Failures are logged and swallowed (side effects fail open).
     */
    public function onCreate($model)
    {
        try {
            if ($model instanceof Chatroom) {
                if ($model->roomType !== 'direct') {
                    return null;
                }
                return $this->notify($model, (string) $model->directUserId, 'started a thread with you');
            }

            $room = Chatroom::findFirstById($model->chatRoomId);
            if (!$room || $room->roomType !== 'group') {
                return null;
            }
            $name = trim(str_replace(['{', '}'], '', (string) $room->subject));
            return $this->notify($room, (string) $model->userId, 'added you to ' . ($name !== '' ? $name : 'a group'));
        } catch (\Exception $e) {
            // Side effects fail open: the room is already saved, so a failed notification must not fail the write
            error_log('ThreadNotification::onCreate failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @param  object $model
     * @return null
     */
    public function onUpdate($model)
    {
        return null;
    }

    /**
     * @param  object $model
     * @return null
     */
    public function onDelete($model)
    {
        return null;
    }

    /**
     * Creates the notification for one person, pointing at the room's People thread page.
     *
     * @param  Chatroom $room   The thread
     * @param  string   $userId The person to tell
     * @param  string   $text   What the actor did, after their name
     * @return object|null
     */
    protected function notify($room, $userId, $text)
    {
        global $currentUser;

        if ($userId === '' || !$currentUser || $currentUser->id === $userId) {
            return null;
        }
        $project = Project::findFirstById($room->projectId);
        if (!$project) {
            return null;
        }

        $notification = CreateModel::execute('systemnotification', [
            'description' => "{{User@{$currentUser->id}}} {$text}",
            'relatedTo' => 'chatroom',
            'relatedId' => $room->id,
            'context' => json_encode([
                'userId' => $currentUser->id,
                'userName' => $currentUser->name,
                'projectShortcode' => $project->shortCode,
                'projectName' => $project->name,
                'roomId' => $room->id,
                'roomType' => $room->roomType,
                'relatedTo' => 'chatroom',
            ]),
        ]);
        $this->recipientService->notifyUsers($notification, [$userId]);

        return $notification;
    }
}
