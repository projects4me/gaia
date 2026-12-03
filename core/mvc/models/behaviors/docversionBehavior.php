<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\MVC\Models\Doc;
use Gaia\MVC\Models\Docversion;
use Gaia\MVC\Models\Docversionstate;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior guards a doc version row (Docs D-006): the doc must exist in
 * the submitted project and not be locked (D-005), the kind rules hold (name
 * only for named, requestId only for checkpoint, restoredFromId only for
 * restore), the state belongs to the same doc and backs no other version, the
 * byteSize is copied from the state, and a version is immutable.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class docversionBehavior extends Behavior implements BehaviorInterface
{
    const KINDS = ['auto', 'named', 'checkpoint', 'restore'];
    const NAME_MAX = 200;
    const REQUEST_ID_MAX = 36;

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
        $this->normalize($model);
        return $this->checkDoc($model)
            && $this->checkKind($model)
            && $this->checkSchemaVersion($model)
            && $this->checkState($model)
            && $this->checkRestoredFrom($model);
    }

    /**
     * A version is never changed.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        return $this->reject($model, 'id', 'A version cannot be changed.');
    }

    /**
     * The doc must exist in the submitted project (the project the ACL
     * checked) and must not be locked (D-005).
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
     * Trim the text fields once, so every check and the stored row see the
     * same value.
     *
     * @param  ModelInterface $model
     * @return void
     */
    protected function normalize($model)
    {
        foreach (['docId', 'projectId', 'stateId', 'name', 'requestId', 'restoredFromId'] as $field) {
            $value = $model->$field ?? null;
            if (is_string($value) && trim($value) !== $value) {
                $model->$field = trim($value);
            }
        }
    }

    /**
     * schemaVersion is a positive integer.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkSchemaVersion($model)
    {
        $value = $model->schemaVersion ?? null;
        $valid = is_int($value) ? $value > 0 : (is_string($value) && ctype_digit($value) && (int) $value > 0);
        if (!$valid) {
            return $this->reject($model, 'schemaVersion', 'schemaVersion must be a positive integer.');
        }
        $model->schemaVersion = (int) $value;
        return true;
    }

    /**
     * The kind is one of the four, and each kind-only field is present for
     * its kind and rejected for every other.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkKind($model)
    {
        $kind = $model->kind ?? null;
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            return $this->reject($model, 'kind', 'kind must be auto, named, checkpoint or restore.');
        }
        $name = $this->text($model->name ?? null);
        if ($kind === 'named') {
            if ($name === '') {
                return $this->reject($model, 'name', 'A named version needs a name.');
            }
            if (mb_strlen($name) > self::NAME_MAX) {
                return $this->reject($model, 'name', 'name must be at most ' . self::NAME_MAX . ' characters.');
            }
        } elseif ($name !== '') {
            return $this->reject($model, 'name', 'Only a named version has a name.');
        }
        $requestId = $this->text($model->requestId ?? null);
        if ($kind !== 'checkpoint' && $requestId !== '') {
            return $this->reject($model, 'requestId', 'Only a checkpoint has a requestId.');
        }
        if (mb_strlen($requestId) > self::REQUEST_ID_MAX) {
            return $this->reject($model, 'requestId', 'requestId must be at most ' . self::REQUEST_ID_MAX . ' characters.');
        }
        $restoredFrom = $this->text($model->restoredFromId ?? null);
        if ($kind === 'restore' && $restoredFrom === '') {
            return $this->reject($model, 'restoredFromId', 'A restore needs restoredFromId.');
        }
        if ($kind !== 'restore' && $restoredFrom !== '') {
            return $this->reject($model, 'restoredFromId', 'Only a restore has restoredFromId.');
        }
        return true;
    }

    /**
     * The state must belong to the same doc and back no other version. The
     * version's byteSize is copied from it.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkState($model)
    {
        $state = $this->findState($model);
        if (!$state) {
            return $this->reject($model, 'stateId', 'stateId must be a state of the same doc.');
        }
        if ($this->findVersionOfState($model)) {
            return $this->reject($model, 'stateId', 'The state already belongs to another version.');
        }
        $model->byteSize = (int) $state->byteSize;
        return true;
    }

    /**
     * A restore points at a version of the same doc.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkRestoredFrom($model)
    {
        if ($this->text($model->restoredFromId ?? null) === '') {
            return true;
        }
        if (!$this->findRestoredFrom($model)) {
            return $this->reject($model, 'restoredFromId', 'restoredFromId must be a version of the same doc.');
        }
        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return Doc|null
     */
    protected function findDoc($model)
    {
        $docId = $this->text($model->docId ?? null);
        $projectId = $this->text($model->projectId ?? null);
        if ($docId === '' || $projectId === '') {
            return null;
        }
        $doc = Doc::findFirst([
            'conditions' => 'id = :docId: AND projectId = :projectId: AND deleted = false',
            'bind' => ['docId' => $docId, 'projectId' => $projectId],
        ]);
        return $doc ?: null;
    }

    /**
     * @param  ModelInterface $model
     * @return Docversionstate|null
     */
    protected function findState($model)
    {
        $stateId = $this->text($model->stateId ?? null);
        if ($stateId === '') {
            return null;
        }
        $state = Docversionstate::findFirst([
            'conditions' => 'id = :id: AND docId = :docId: AND deleted = false',
            'bind' => ['id' => $stateId, 'docId' => $this->text($model->docId)],
        ]);
        return $state ?: null;
    }

    /**
     * @param  ModelInterface $model
     * @return Docversion|null
     */
    protected function findVersionOfState($model)
    {
        $version = Docversion::findFirst([
            'conditions' => 'stateId = :stateId: AND deleted = false',
            'bind' => ['stateId' => $this->text($model->stateId)],
        ]);
        return $version ?: null;
    }

    /**
     * @param  ModelInterface $model
     * @return Docversion|null
     */
    protected function findRestoredFrom($model)
    {
        $version = Docversion::findFirst([
            'conditions' => 'id = :id: AND docId = :docId: AND deleted = false',
            'bind' => ['id' => $this->text($model->restoredFromId), 'docId' => $this->text($model->docId)],
        ]);
        return $version ?: null;
    }

    /**
     * @param  mixed $value
     * @return string
     */
    private function text($value)
    {
        return is_scalar($value) ? trim((string) $value) : '';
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
