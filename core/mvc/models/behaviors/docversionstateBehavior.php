<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\MVC\Models\Doc;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior guards the snapshot of a doc version (Docs D-006): the doc must
 * exist in the submitted project, the byteSize is the length of the
 * stored state, no snapshot is created while the doc is locked (D-005), and a
 * snapshot is immutable, so any update is refused.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class docversionstateBehavior extends Behavior implements BehaviorInterface
{
    /**
     * Returning false from a before* event cancels the save.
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
        return $this->setByteSize($model) && $this->checkDoc($model);
    }

    /**
     * A snapshot is never changed.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        return $this->reject($model, 'id', 'A version state cannot be changed.');
    }

    /**
     * The byteSize is the length of the stored state (the base64 text), whatever
     * the request sent. A state that is not a string is rejected.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function setByteSize($model)
    {
        $state = $model->state ?? null;
        if ($state !== null && !is_string($state)) {
            return $this->reject($model, 'state', 'state must be a string.');
        }
        $model->byteSize = strlen((string) $state);
        return true;
    }

    /**
     * The doc must exist in the submitted project (the project the ACL checked),
     * and must not be locked (D-005). The doc is loaded once.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkDoc($model)
    {
        $doc = $this->findDoc($model);
        if (!$doc) {
            return $this->reject($model, 'docId', 'docId must be a doc of the same project.');
        }
        if (docBehavior::isLocked($doc->locked)) {
            return $this->reject($model, 'docId', 'The doc is locked; its content cannot be changed.');
        }

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return Doc|null
     */
    protected function findDoc($model)
    {
        $docId = trim((string) ($model->docId ?? ''));
        $projectId = trim((string) ($model->projectId ?? ''));
        if ($docId === '' || $projectId === '') {
            return null;
        }
        $model->docId = $docId;
        $doc = Doc::findFirst([
            'conditions' => 'id = :docId: AND projectId = :projectId: AND deleted = false',
            'bind' => ['docId' => $docId, 'projectId' => $projectId],
        ]);

        return $doc ?: null;
    }

    /**
     * Add a validation message and cancel the save.
     *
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
