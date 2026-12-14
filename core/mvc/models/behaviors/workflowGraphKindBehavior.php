<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Workflows\IntegrationFlowAccess;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * A node or edge of an integration flow is written, changed or deleted only
 * by a caller with `workspace.update` (403, Workflows D-005). The workflow
 * checked is the stored one, as a node or edge never changes its workflow.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class workflowGraphKindBehavior extends Behavior implements BehaviorInterface
{
    /**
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
        $this->access()->authorizeWorkflow((string) $model->readAttribute('workflowId'));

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
        $workflowId = is_array($snapshot) && isset($snapshot['workflowId'])
            ? $snapshot['workflowId']
            : $model->readAttribute('workflowId');
        $this->access()->authorizeWorkflow((string) $workflowId);

        return true;
    }

    /**
     * @return IntegrationFlowAccess
     */
    protected function access()
    {
        return new IntegrationFlowAccess();
    }
}
