<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Workflows\IntegrationFlowAccess;
use Gaia\Libraries\Workflows\WorkflowKind;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * A workflow's kind (Workflows D-005): business unless the create says
 * otherwise, one of {@see WorkflowKind::ALL}, and never changed (422).
 * Creating, editing or deleting an integration flow needs `workspace.update`
 * (403, {@see IntegrationFlowAccess}).
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class workflowKindBehavior extends Behavior implements BehaviorInterface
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
     * @throws \Gaia\Exception\Access
     */
    protected function beforeValidationOnCreate($model)
    {
        $kind = WorkflowKind::orDefault($model->readAttribute('kind'));
        $model->writeAttribute('kind', $kind);
        if (!WorkflowKind::isKnown($kind)) {
            return $this->reject($model, WorkflowKind::UNKNOWN);
        }
        $this->access()->authorizeKind($kind);

        return true;
    }

    /**
     * A soft delete is an update too, so it passes the same check.
     *
     * @param  ModelInterface $model
     * @return bool
     * @throws \Gaia\Exception\Access
     */
    protected function beforeValidationOnUpdate($model)
    {
        $snapshot = $model->getSnapshotData();
        $snapshot = is_array($snapshot) ? $snapshot : [];
        if (empty($model->isDeleting) && WorkflowKind::isChange($snapshot, $model->readAttribute('kind'))) {
            return $this->reject($model, WorkflowKind::FIXED);
        }

        $stored = array_key_exists('kind', $snapshot) ? $snapshot['kind'] : $model->readAttribute('kind');
        $this->access()->authorizeKind($stored);

        return true;
    }

    /**
     * @return IntegrationFlowAccess
     */
    protected function access()
    {
        return new IntegrationFlowAccess();
    }

    /**
     * @param  ModelInterface $model
     * @param  string         $message
     * @return bool
     */
    private function reject($model, $message)
    {
        $model->appendMessage(new Message($message, 'kind', 'InvalidValue'));
        return false;
    }
}
