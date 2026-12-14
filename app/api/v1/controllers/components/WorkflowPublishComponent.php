<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Libraries\Workflows\WorkflowPublisher;
use Phalcon\Events\Event;

/**
 * Finishes a publish (Workflows D-001): once `POST /workflowversion` has written the version, the workflow becomes
 * Active at that number and its schedules follow, in the same transaction, so the version, the workflow and the
 * schedules commit together or roll back together.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowPublishComponent
{
    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The new Workflowversion, inside the save's transaction.
     * @return void
     * @throws \RuntimeException When the workflow cannot be activated; the publish rolls back
     */
    public function afterCreateInTransaction(Event $event, $controller, $model)
    {
        $workflow = (new WorkflowPublisher())->activate((string) $model->workflowId);
        WorkflowSchedulesComponent::syncWorkflow($workflow->getWriteConnection(), (string) $workflow->id);
    }
}
