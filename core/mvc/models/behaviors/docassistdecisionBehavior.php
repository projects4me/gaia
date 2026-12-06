<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\MVC\Models\Docassist;
use Gaia\MVC\Models\Docassistdecision;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior guards the record of what became of a Docassist suggestion (Docs AI, Docassistdecision).
 *
 * Create: the Docassist row exists and belongs to the doc named (docId), the project always comes from that row (a
 * different projectId is refused), the outcome is one of OUTCOMES, the suggestion id is present, and a reason is only
 * for a rejected suggestion. A second row for the same (docassistId, suggestionId) is refused, so a retried report is
 * safe. The run's status is not checked: a decision may arrive after the run is closed.
 *
 * Update: the only change is adding a reason to a rejected row that has none, by the person who created it.
 * There is no delete route.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class docassistdecisionBehavior extends Behavior implements BehaviorInterface
{
    const OUTCOMES = ['accepted', 'edited', 'rejected', 'expired'];
    const REASON_MAX = 500;
    const SUGGESTION_MAX = 100;

    /**
     * Fields no update may change.
     */
    const FIXED = ['docassistId', 'docId', 'projectId', 'suggestionId', 'outcome', 'createdUser', 'dateCreated', 'deleted'];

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
        $docassist = $this->findDocassist($model);
        if (!$docassist) {
            return $this->reject($model, 'docassistId', 'docassistId must be an existing Docassist request.');
        }
        $docId = $model->docId ?? null;
        if (!is_string($docId) || $docId === '' || $docId !== (string) $docassist->docId) {
            return $this->reject($model, 'docId', 'docId must be the doc of the Docassist request.');
        }
        // The ACL scope was checked against the payload's projectId; a different project would be a cross-project write.
        $payloadProject = $model->projectId ?? null;
        if (is_string($payloadProject) && $payloadProject !== '' && $payloadProject !== (string) $docassist->projectId) {
            return $this->reject($model, 'projectId', 'projectId must be the project of the Docassist request.');
        }
        $model->projectId = (string) $docassist->projectId;
        return $this->checkSuggestion($model) && $this->checkOutcome($model) && $this->checkNotReported($model);
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        global $currentUser;
        $snapshot = $model->getSnapshotData();
        foreach (self::FIXED as $field) {
            if ((string) ($model->$field ?? '') !== (string) ($snapshot[$field] ?? '')) {
                return $this->reject($model, $field, $field . ' cannot be changed.');
            }
        }
        $userId = (string) ($currentUser->id ?? '');
        if ($userId === '' || $userId !== (string) ($snapshot['createdUser'] ?? '')) {
            return $this->reject($model, 'createdUser', 'Only the person who decided can add the reason.');
        }
        if (($snapshot['outcome'] ?? null) !== 'rejected') {
            return $this->reject($model, 'reason', 'A reason can only be added to a rejected suggestion.');
        }
        $before = $snapshot['reason'] ?? null;
        if ($before !== null && $before !== '') {
            if ((string) ($model->reason ?? '') !== (string) $before) {
                return $this->reject($model, 'reason', 'The reason is already set and cannot be changed.');
            }
            return true;
        }
        return $this->checkReason($model);
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkSuggestion($model)
    {
        $id = $model->suggestionId ?? null;
        if (!is_string($id) || trim($id) === '' || mb_strlen($id) > self::SUGGESTION_MAX) {
            return $this->reject($model, 'suggestionId', 'suggestionId is required, at most ' . self::SUGGESTION_MAX . ' characters.');
        }
        return true;
    }

    /**
     * The outcome is one of OUTCOMES; a reason is only for rejected (blank counts as none).
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkOutcome($model)
    {
        $outcome = $model->outcome ?? null;
        if (!is_string($outcome) || !in_array($outcome, self::OUTCOMES, true)) {
            return $this->reject($model, 'outcome', 'outcome must be one of ' . implode(', ', self::OUTCOMES) . '.');
        }
        $reason = $model->reason ?? null;
        if (is_string($reason) && trim($reason) === '') {
            $reason = $model->reason = null;
        }
        if ($reason === null) {
            return true;
        }
        if ($outcome !== 'rejected') {
            return $this->reject($model, 'reason', 'A reason is only for a rejected suggestion.');
        }
        return $this->checkReason($model);
    }

    /**
     * A reason is a non-blank string of at most REASON_MAX characters.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkReason($model)
    {
        $reason = $model->reason ?? null;
        if (!is_string($reason) || trim($reason) === '') {
            return $this->reject($model, 'reason', 'reason is required.');
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            return $this->reject($model, 'reason', 'reason must be at most ' . self::REASON_MAX . ' characters.');
        }
        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkNotReported($model)
    {
        if ($this->existingDecision((string) $model->docassistId, (string) $model->suggestionId)) {
            return $this->reject($model, 'suggestionId', 'This suggestion already has a recorded decision.');
        }
        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return Docassist|null
     */
    protected function findDocassist($model)
    {
        $id = $model->docassistId ?? null;
        if (!is_string($id) || $id === '') {
            return null;
        }
        $row = Docassist::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $id],
        ]);
        return $row ?: null;
    }

    /**
     * @param  string $docassistId
     * @param  string $suggestionId
     * @return Docassistdecision|null
     */
    protected function existingDecision($docassistId, $suggestionId)
    {
        $row = Docassistdecision::findFirst([
            'conditions' => 'docassistId = :docassistId: AND suggestionId = :suggestionId:',
            'bind' => ['docassistId' => $docassistId, 'suggestionId' => $suggestionId],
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
