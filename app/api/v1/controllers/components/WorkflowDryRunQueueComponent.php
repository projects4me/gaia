<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components;

use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Workflows\WorkflowDryRunJob;
use Phalcon\Events\Event;

/**
 * Queues the `workflow.dryrun` job of a new dry run in the transaction that saves it (Runtime D-001, Workflows D-014),
 * so the row and its job commit together or not at all.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\MVC\REST\Controllers\Components
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowDryRunQueueComponent
{
    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The new Workflowdryrun, inside the save's transaction.
     * @return void
     */
    public function afterCreateInTransaction(Event $event, $controller, $model)
    {
        $queue = new PostgresJobQueue($model->getWriteConnection(), RuntimeConfig::fromSettings());
        (new WorkflowDryRunJob($model->getWriteConnection(), $queue))->queue((string) $model->id);
    }
}
