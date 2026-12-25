<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Capacity\CapacityEstimateRefusal;
use Gaia\Libraries\Capacity\CapacityEstimateRequest;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Computes a capacity estimate as it is created (Capacity D-002): only `workflowId` and `workflowVersionId` are taken
 * from the request; CapacityEstimateRequest runs the estimator and the verdict is stored with the row. An estimate is
 * never changed by a request.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class capacityestimateBehavior extends Behavior implements BehaviorInterface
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
        try {
            $prepared = $this->request()->prepare($model->workflowId ?? null, $model->workflowVersionId ?? null);
        } catch (CapacityEstimateRefusal $refusal) {
            return $this->reject($model, $refusal->field(), $refusal->getMessage());
        }
        $model->workflowId = $prepared['workflowId'];
        $model->workflowVersionId = $prepared['workflowVersionId'];
        $model->verdict = $prepared['verdict'];
        $model->deleted = 0;

        return true;
    }

    /**
     * An estimate is never changed by a request.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        return $this->reject($model, 'id', 'A capacity estimate cannot be changed.');
    }

    /**
     * @return CapacityEstimateRequest
     */
    protected function request(): CapacityEstimateRequest
    {
        return new CapacityEstimateRequest();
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
