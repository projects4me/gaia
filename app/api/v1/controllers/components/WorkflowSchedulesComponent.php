<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Libraries\Clock\ScheduleSync;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\WorkflowSchedules;
use Phalcon\Db\Adapter\AdapterInterface;
use Phalcon\Events\Event;

/**
 * Keeps a workflow's schedules in line with it when it is saved (Clock D-005): activating it (a new version) defines
 * and activates one Schedule per schedule trigger node, and disables the schedules of nodes it no longer has;
 * disabling it, or saving it in Draft, disables all of them. It listens to the 'InTransaction' event RestController
 * fires inside the save's transaction, so the schedules commit with the save or roll back with it.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowSchedulesComponent
{
    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The saved Workflow, inside the save's transaction.
     * @return void
     */
    public function afterUpdateInTransaction(Event $event, $controller, $model)
    {
        self::syncWorkflow($model->getWriteConnection(), (string) $model->id);
    }

    /**
     * Sync one workflow's schedules on a connection that is inside the save's transaction (also used when publishing
     * a version activates the workflow, WorkflowPublishComponent).
     *
     * @param  AdapterInterface $db
     * @param  string           $workflowId
     * @return void
     */
    public static function syncWorkflow(AdapterInterface $db, string $workflowId): void
    {
        $config = RuntimeConfig::fromSettings();
        ScheduleSync::onConnection($db, $config)->syncWithin(
            WorkflowSchedules::OWNER_TYPE,
            (new WorkflowSchedules($config))->declaredFor($workflowId),
            WorkflowSchedules::prefix($workflowId)
        );
    }
}
