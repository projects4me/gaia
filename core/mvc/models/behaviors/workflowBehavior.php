<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Capacity\PublishCapacityCheck;
use Gaia\Libraries\Workflows\LiveRecords;
use Gaia\Libraries\Workflows\WorkflowCascade;
use Gaia\Libraries\Workflows\WorkflowPublication;
use Gaia\Libraries\Workflows\WorkflowPublisher;
use Gaia\Libraries\Workflows\WorkflowScope;
use Gaia\Libraries\Workflows\WorkflowStatus;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior checks a workflow as it is saved: `status` is Draft, Active
 * or Disabled, `scope` is a JSON list of existing project ids (a list sent
 * as JSON is stored as its JSON text; an Active workflow needs at least one
 * project, as there are no workflows outside projects) and `ownerId` names
 * an existing user, `allowWorkflowTriggers` is a boolean (false for a new
 * workflow) and `selfTriggerLimit` a whole number (0 for a new workflow;
 * Workflows D-003). Activating a workflow publishes it (WorkflowPublisher,
 * Workflows D-001): its whole graph must run (`WorkflowGraph::errors`) and
 * its projected load must fit (PublishCapacityCheck, PP-018 §6.3); a
 * graph that differs from the latest Workflowversion becomes the next
 * version, written in the update's transaction, and an unchanged one
 * activates the latest version again. While active, `version` follows the
 * latest version; it is never written directly.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class workflowBehavior extends Behavior implements BehaviorInterface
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
     * A new workflow has no graph yet, so it cannot start out active.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnCreate($model)
    {
        $status = $model->readAttribute('status');
        if ($status === null || $status === '') {
            $model->writeAttribute('status', WorkflowStatus::DRAFT);
        }
        $model->writeAttribute('version', 0);
        // A new workflow opts in to triggers from workflows; the column default (true) is for those from before.
        if (self::isUnset($model->readAttribute('allowWorkflowTriggers'))) {
            $model->writeAttribute('allowWorkflowTriggers', WorkflowCascade::NEW_ALLOWS_WORKFLOW_TRIGGERS);
        }
        if (self::isUnset($model->readAttribute('selfTriggerLimit'))) {
            $model->writeAttribute('selfTriggerLimit', WorkflowCascade::NEW_SELF_TRIGGER_LIMIT);
        }

        if (!$this->checkFields($model)) {
            return false;
        }

        return $model->readAttribute('status') !== WorkflowStatus::ACTIVE
            || $this->reject($model, 'status', 'Add a trigger and its steps before activating a workflow.');
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        $snapshot = $model->getSnapshotData();
        $snapshot = is_array($snapshot) ? $snapshot : [];
        $storedVersion = isset($snapshot['version']) ? (int) $snapshot['version'] : 0;
        $model->writeAttribute('version', $storedVersion);

        if (!empty($model->isDeleting)) {
            return true;
        }
        if (!$this->checkFields($model)) {
            return false;
        }

        if ($model->readAttribute('status') !== WorkflowStatus::ACTIVE) {
            return true;
        }
        $storedStatus = isset($snapshot['status']) ? (string) $snapshot['status'] : null;
        if ($storedStatus === WorkflowStatus::ACTIVE) {
            // An active workflow runs its latest version (a publish moves it on); one from before versions keeps its count.
            $latest = $this->publisher()->latestNumber((string) $model->id);
            $model->writeAttribute('version', $latest > 0 ? $latest : $storedVersion);
            return true;
        }

        return $this->activate($model);
    }

    /**
     * After an activation that changed the graph, write its version in the same transaction.
     *
     * @param  ModelInterface $model
     * @return void
     * @throws \RuntimeException When the version is refused, so the update rolls back
     */
    protected function afterUpdate($model)
    {
        $plan = $model->pendingPublication ?? null;
        if (!$plan instanceof WorkflowPublication) {
            return;
        }
        $capacity = $model->pendingCapacity ?? null;
        $model->pendingPublication = null;
        $model->pendingCapacity = null;
        $this->publisher()->record((string) $model->id, $plan, is_array($capacity) ? $capacity : null);
    }

    /**
     * Activating publishes through WorkflowPublisher (Workflows D-001): the graph must run and its projected load
     * must fit (PublishCapacityCheck, PP-018 §6.3: near the limit only with `confirmLoad: true`, never above the
     * ceiling); a draft that differs from the latest version becomes the next version (written after the update, with
     * the check's verdict), otherwise the latest is activated again.
     *
     * @param  ModelInterface $model
     * @return bool
     * @throws \Gaia\Exception\CapacityRefused When the projected load is refused
     */
    protected function activate($model)
    {
        $plan = $this->publisher()->plan((string) $model->id);
        foreach ($plan->errors() as $error) {
            $model->appendMessage(new Message($error, 'status', 'InvalidValue'));
        }
        if ($plan->errors() !== []) {
            return false;
        }
        $capacity = $this->capacity()->check((string) $model->id, ($model->confirmLoad ?? null) === true, $this->currentUserId());
        $model->writeAttribute('version', $plan->number());
        if ($plan->isChange()) {
            $model->pendingPublication = $plan;
            $model->pendingCapacity = $capacity;
        }

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkFields($model)
    {
        if (!in_array($model->readAttribute('status'), WorkflowStatus::ALL, true)) {
            return $this->reject($model, 'status', 'status must be one of ' . implode(', ', WorkflowStatus::ALL) . '.');
        }

        if (!$this->checkScope($model) || !$this->checkOwner($model) || !$this->checkCascade($model)) {
            return false;
        }

        return $model->readAttribute('status') !== WorkflowStatus::ACTIVE
            || WorkflowScope::decode($model->readAttribute('scope')) !== []
            || $this->reject($model, 'scope', 'An active workflow must belong to at least one project.');
    }

    /**
     * `allowWorkflowTriggers` is a boolean and `selfTriggerLimit` a whole
     * number of 0 or more; both are stored normalized. A field the save
     * leaves unset keeps its stored value (a create sets both first).
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkCascade($model)
    {
        $allows = $model->readAttribute('allowWorkflowTriggers');
        if (!self::isUnset($allows)) {
            if (!WorkflowCascade::isFlag($allows)) {
                return $this->reject($model, 'allowWorkflowTriggers', 'allowWorkflowTriggers must be true or false.');
            }
            $model->writeAttribute('allowWorkflowTriggers', WorkflowCascade::allows($allows));
        }

        $limit = $model->readAttribute('selfTriggerLimit');
        if (!self::isUnset($limit)) {
            if (!WorkflowCascade::isLimit($limit)) {
                return $this->reject($model, 'selfTriggerLimit', 'selfTriggerLimit must be a whole number of 0 or more.');
            }
            $model->writeAttribute('selfTriggerLimit', (int) $limit);
        }

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkScope($model)
    {
        $scope = $model->readAttribute('scope');
        if ($scope === null || $scope === '') {
            $scope = [];
        } elseif (!is_array($scope)) {
            $scope = json_decode((string) $scope, true);
        }

        $isList = is_array($scope) && ($scope === [] || array_keys($scope) === range(0, count($scope) - 1));
        if (!$isList) {
            return $this->reject($model, 'scope', 'scope must be a JSON list of project ids.');
        }
        foreach ($scope as $projectId) {
            if (!is_string($projectId) || !$this->exists('Project', $projectId)) {
                return $this->reject($model, 'scope', 'scope must list existing projects.');
            }
        }

        $model->writeAttribute('scope', json_encode(array_values(array_unique($scope))));
        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkOwner($model)
    {
        $ownerId = $model->readAttribute('ownerId');
        if ($ownerId === null || $ownerId === '' || $this->exists('User', (string) $ownerId)) {
            return true;
        }

        return $this->reject($model, 'ownerId', 'ownerId must be an existing user.');
    }

    /**
     * @return WorkflowPublisher
     */
    protected function publisher()
    {
        return new WorkflowPublisher();
    }

    /**
     * @return PublishCapacityCheck
     */
    protected function capacity()
    {
        return new PublishCapacityCheck();
    }

    /**
     * @return string|null
     */
    protected function currentUserId()
    {
        global $currentUser;

        return isset($currentUser->id) && $currentUser->id !== '' ? (string) $currentUser->id : null;
    }

    /**
     * Whether a live (not deleted) row of the model has this id.
     *
     * @param  string $model
     * @param  string $id
     * @return bool
     */
    protected function exists($model, $id)
    {
        return (new LiveRecords())->exists($model, $id);
    }

    /**
     * @param  mixed $value
     * @return bool
     */
    private static function isUnset($value)
    {
        return $value === null || $value === '';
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
