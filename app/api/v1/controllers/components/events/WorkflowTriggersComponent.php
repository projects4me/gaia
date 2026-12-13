<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events;

use Gaia\Libraries\Runtime\EventOrigin;
use Gaia\Libraries\Workflows\TriggerEventCatalog;
use Gaia\Libraries\Workflows\WorkflowChangeEvents;
use Phalcon\Events\Event;

/**
 * Writes the workflow trigger events of a person's create or update (see
 * TriggerEventCatalog) to the outbox (PP-001), with the person as their
 * origin; the runtime's dispatcher lane starts the workflows they trigger. A
 * request never runs a workflow itself.
 *
 * It listens to the 'InTransaction' events RestController fires inside the
 * save's transaction, so the rows commit with the write or roll back with it:
 * a failure to write them throws and fails the write, since an outbox row must
 * exist if and only if the change committed.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\MVC\REST\Controllers\Components\Events
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowTriggersComponent
{
    /**
     * @var WorkflowChangeEvents
     */
    protected $events;

    /**
     * @param WorkflowChangeEvents|null $events Where the events go; the outbox by default.
     */
    public function __construct(?WorkflowChangeEvents $events = null)
    {
        $this->events = $events ?: new WorkflowChangeOutbox();
    }

    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The saved record, inside the save's transaction.
     * @return void
     */
    public function afterCreateInTransaction(Event $event, $controller, $model)
    {
        $this->events->changed($model, TriggerEventCatalog::ON_CREATE, $this->origin());
    }

    /**
     * @param  Event $event
     * @param  mixed $controller
     * @param  mixed $model The saved record with its audit diff, inside the save's transaction.
     * @return void
     */
    public function afterUpdateInTransaction(Event $event, $controller, $model)
    {
        $this->events->changed($model, TriggerEventCatalog::ON_UPDATE, $this->origin());
    }

    /**
     * The person whose request made the write.
     *
     * @return EventOrigin
     * @throws \LogicException when the request has no user (only users write the records that raise trigger events)
     */
    protected function origin()
    {
        global $currentUser;

        $userId = isset($currentUser->id) ? (string) $currentUser->id : '';
        if ($userId === '') {
            throw new \LogicException('A write that raises workflow trigger events needs a user.');
        }

        return EventOrigin::person($userId);
    }
}
