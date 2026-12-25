<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Capacity\PublishCapacityCheck;
use Gaia\Libraries\Workflows\WorkflowPublication;
use Gaia\Libraries\Workflows\WorkflowPublisher;
use Gaia\Libraries\Workflows\WorkflowScope;
use Gaia\MVC\Models\Workflow;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior publishes a workflow version as it is created (Workflows D-001): only `workflowId` is taken from the
 * request; the workflow must exist and belong to a project (it becomes Active), and its draft must run and differ
 * from its latest version. WorkflowPublisher then fills the number (latest + 1), the graph and its hash, who
 * published it and when. A version that WorkflowPublisher::record writes for a workflow activated by PATCH carries
 * the plan made before that update (`publication`), which is used as it is, with the verdict of that activation's
 * capacity check. Otherwise the draft's projected load is checked (PublishCapacityCheck, PP-018 §6.3): near the limit
 * the publish needs `confirmLoad: true` (409 without), above the ceiling it is refused (422), and the verdict is
 * stored as `capacityVerdict`. A version is never changed.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class workflowversionBehavior extends Behavior implements BehaviorInterface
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
     * @throws \Gaia\Exception\CapacityRefused When the projected load is refused
     */
    protected function beforeValidationOnCreate($model)
    {
        $workflowId = is_scalar($model->workflowId ?? null) ? trim((string) $model->workflowId) : '';
        $scope = $workflowId === '' ? null : $this->workflowScope($workflowId);
        if ($scope === null) {
            return $this->reject($model, 'workflowId', 'workflowId must be an existing workflow.');
        }
        if ($scope === []) {
            return $this->reject($model, 'workflowId', 'An active workflow must belong to at least one project.');
        }
        $model->workflowId = $workflowId;
        $model->deleted = 0;

        $publisher = $this->publisher();
        $planned = $model->publication ?? null;
        $plan = $planned instanceof WorkflowPublication ? $planned : $publisher->plan($workflowId);
        $refusals = $plan->refusals();
        foreach ($refusals as $refusal) {
            $model->appendMessage(new Message($refusal, 'workflowId', 'InvalidValue'));
        }
        if ($refusals !== []) {
            return false;
        }
        $userId = $this->currentUserId();
        if (!$planned instanceof WorkflowPublication) {
            // A version WorkflowPublisher::record writes carries the verdict of the activation's check.
            $verdict = $this->capacity()->check($workflowId, ($model->confirmLoad ?? null) === true, $userId);
            $model->capacityVerdict = WorkflowPublisher::encodeVerdict($verdict);
        }
        $publisher->stamp($model, $plan, $userId);

        return true;
    }

    /**
     * A version is never changed.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        return $this->reject($model, 'id', 'A workflow version cannot be changed.');
    }

    /**
     * The project ids of the live workflow, or null when there is none.
     *
     * @param  string $workflowId
     * @return string[]|null
     */
    protected function workflowScope(string $workflowId): ?array
    {
        $workflow = Workflow::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $workflowId],
        ]);

        return $workflow ? WorkflowScope::decode($workflow->scope) : null;
    }

    /**
     * @return WorkflowPublisher
     */
    protected function publisher(): WorkflowPublisher
    {
        return new WorkflowPublisher();
    }

    /**
     * @return PublishCapacityCheck
     */
    protected function capacity(): PublishCapacityCheck
    {
        return new PublishCapacityCheck();
    }

    /**
     * @return string|null
     */
    protected function currentUserId(): ?string
    {
        global $currentUser;

        return isset($currentUser->id) && $currentUser->id !== '' ? (string) $currentUser->id : null;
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
