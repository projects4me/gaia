<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\MVC\Models\Doc;
use Gaia\MVC\Models\Docaioptout;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior guards a person's opt-out of proactive AI on a doc (Docs AI, Docaioptout).
 *
 * Gaia has no per-user record scope, so the behavior enforces it: the user is always the current user (a payload
 * naming someone else is refused), the project comes from the doc (a different projectId is refused), a second
 * active opt-out for the same doc and user is refused, and only the user the row belongs to may delete it. The row
 * is soft-deleted (softDeleteBehavior) when the person opts back in, and a soft-deleted row never changes again.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class docaioptoutBehavior extends Behavior implements BehaviorInterface
{
    /**
     * Returning false from a before* event cancels the save or delete.
     *
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     */
    public function notify($eventType, ModelInterface $model)
    {
        if (method_exists($this, $eventType)) {
            return $this->$eventType($model);
        }
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnCreate($model)
    {
        global $currentUser;
        $userId = (string) ($currentUser->id ?? '');
        if ($userId === '') {
            return $this->reject($model, 'userId', 'An opt-out needs a signed-in user.');
        }
        $named = $model->userId ?? null;
        if ($named !== null && $named !== '' && (!is_string($named) || $named !== $userId)) {
            return $this->reject($model, 'userId', 'A person can only opt themselves out.');
        }
        $doc = $this->findDoc($model);
        if (!$doc) {
            return $this->reject($model, 'docId', 'docId must be an existing doc.');
        }
        // The ACL scope was checked against the payload's projectId; a different project would be a cross-project write.
        $payloadProject = $model->projectId ?? null;
        if (is_string($payloadProject) && $payloadProject !== '' && $payloadProject !== (string) $doc->projectId) {
            return $this->reject($model, 'projectId', 'projectId must be the project of the doc.');
        }
        $model->projectId = (string) $doc->projectId;
        $model->userId = $userId;
        if ($this->activeRow((string) $doc->id, $userId)) {
            return $this->reject($model, 'userId', 'You have already opted out of AI on this doc.');
        }
        return true;
    }

    /**
     * No update route; the only update is the soft delete's own write of the deleted flag, by the row's user.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        if (!(isset($model->isDeleting) && $model->isDeleting)) {
            return $this->reject($model, 'id', 'An opt-out cannot be changed; opt back in to delete it.');
        }
        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeDelete($model)
    {
        global $currentUser;
        $userId = (string) ($currentUser->id ?? '');
        if ($userId === '' || $userId !== (string) ($model->userId ?? '')) {
            return $this->reject($model, 'userId', 'Only the person who opted out can opt back in.');
        }
        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return Doc|null
     */
    protected function findDoc($model)
    {
        $docId = $model->docId ?? null;
        if (!is_string($docId) || $docId === '') {
            return null;
        }
        $doc = Doc::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $docId],
        ]);
        return $doc ?: null;
    }

    /**
     * @param  string $docId
     * @param  string $userId
     * @return Docaioptout|null
     */
    protected function activeRow($docId, $userId)
    {
        $row = Docaioptout::findFirst([
            'conditions' => 'docId = :docId: AND userId = :userId: AND deleted = false',
            'bind' => ['docId' => $docId, 'userId' => $userId],
        ]);
        return $row ?: null;
    }

    /**
     * @param  ModelInterface $model
     * @param  string         $field
     * @param  string         $message
     * @return bool
     */
    private function reject($model, $field, $message)
    {
        $model->appendMessage(new Message($message, $field, 'InvalidValue'));
        return false;
    }
}
