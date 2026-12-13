<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events;

use Gaia\Libraries\Workflows\TriggerDispatcher;
use Gaia\Libraries\Workflows\TriggerEventCatalog;
use Gaia\Libraries\Workflows\TriggerPayload;
use Gaia\Libraries\Workflows\WorkflowRunner;
use Gaia\MVC\REST\Controllers\Components\Events\Support\ProjectIdResolver;
use Phalcon\Events\Event;

/**
 * Raises the workflow trigger events of a successful create or update (see
 * TriggerEventCatalog) and hands each to the workflows it starts. Like live
 * events this fails open: a workflow problem never fails the user's write.
 * The writes a workflow run makes go to the outbox instead
 * (WorkflowChangeOutbox), so the runs they start are runs of their own.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\MVC\REST\Controllers\Components\Events
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowTriggersComponent
{
    /**
     * @var WorkflowTriggerPayloads
     */
    protected $payloads;

    /**
     * @var TriggerDispatcher|null Built on first use, so a write that raises
     *                             no trigger event never touches it.
     */
    protected $dispatcher;

    /**
     * @param TriggerEventCatalog|null $catalog
     * @param TriggerPayload|null      $payloads
     * @param TriggerDispatcher|null   $dispatcher
     * @param ProjectIdResolver|null   $resolver
     */
    public function __construct(
        ?TriggerEventCatalog $catalog = null,
        ?TriggerPayload $payloads = null,
        ?TriggerDispatcher $dispatcher = null,
        ?ProjectIdResolver $resolver = null
    ) {
        $this->payloads = new WorkflowTriggerPayloads($catalog, $payloads, $resolver);
        $this->dispatcher = $dispatcher;
    }

    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The persisted record.
     * @return void
     */
    public function afterCreate(Event $event, $controller, $model)
    {
        $this->raise($model, TriggerEventCatalog::ON_CREATE, []);
    }

    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The persisted record, with its audit diff.
     * @return void
     */
    public function afterUpdate(Event $event, $controller, $model)
    {
        $audit = isset($model->audit) && is_array($model->audit) ? $model->audit : [];
        if ($audit) {
            $this->raise($model, TriggerEventCatalog::ON_UPDATE, $audit);
        }
    }

    /**
     * Hands each event the write raised to the dispatcher.
     *
     * @param  mixed  $model
     * @param  string $on
     * @param  array  $audit field => ['old' => ..., 'new' => ...]
     * @return void
     */
    protected function raise($model, $on, array $audit)
    {
        global $logger;

        try {
            foreach ($this->payloads->of($model, $on, $audit) as $payload) {
                $this->dispatcher()->dispatch($payload);
            }
        } catch (\Throwable $e) {
            if ($logger) {
                $logger->error('Workflow trigger failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * @return TriggerDispatcher
     */
    protected function dispatcher()
    {
        if ($this->dispatcher === null) {
            $this->dispatcher = new TriggerDispatcher(null, $this->runner());
        }

        return $this->dispatcher;
    }

    /**
     * A workflow runner whose changes go to the outbox and whose 'Run agent'
     * steps reach the agents' runtimes.
     *
     * @return WorkflowRunner
     */
    public function runner()
    {
        return new WorkflowRunner(new WorkflowChangeOutbox(), null, null, null, null, null, new AgentRunLiveEvents(), new WorkflowRunLiveEvents());
    }
}
