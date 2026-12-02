<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Events;

use Gaia\MVC\REST\Controllers\Components\Events\Support\EventNames;
use Phalcon\Events\Event;

/**
 * This component publishes doc create, update and delete events. It never
 * publishes doc content: Doccontent saves raise no events.
 *
 * @class   DocLiveEventsComponent
 * @package Gaia\MVC\REST\Controllers\Components\Events
 */
class DocLiveEventsComponent extends LiveEventsComponent
{
    /**
     * Doc fields included on doc.created.
     *
     * @var  array
     * @type array
     */
    const CREATED_FIELDS = array(
        'title',
        'ownerId',
        'locked',
    );

    /**
     * Doc fields whose change publishes doc.updated.
     *
     * @var  array
     * @type array
     */
    const UPDATED_FIELDS = array(
        'title',
        'ownerId',
        'locked',
    );

    /**
     * Publishes doc.created after a successful persist.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The persisted doc.
     * @method afterCreate
     * @return void
     */
    public function afterCreate(Event $event, $controller, $model)
    {
        $this->publishDocEvent(EventNames::DOC_CREATED, $model, $this->pick(self::CREATED_FIELDS, $model));
    }

    /**
     * Publishes doc.updated when title, owner or lock changed.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The persisted doc.
     * @method afterUpdate
     * @return void
     */
    public function afterUpdate(Event $event, $controller, $model)
    {
        $changes = $this->changesFromAudit($model, self::UPDATED_FIELDS);
        if (empty($changes)) {
            return;
        }

        $this->publishDocEvent(EventNames::DOC_UPDATED, $model, $changes);
    }

    /**
     * Publishes doc.deleted after a successful delete.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The deleted doc.
     * @method afterDelete
     * @return void
     */
    public function afterDelete(Event $event, $controller, $model)
    {
        $this->publishDocEvent(EventNames::DOC_DELETED, $model, array());
    }

    /**
     * Publishes a doc event with the doc id in meta.
     *
     * @param  string $eventName Allowlisted doc event name.
     * @param  mixed  $model     The doc model.
     * @param  array  $changes   Field values the client can apply.
     * @method publishDocEvent
     * @return void
     */
    protected function publishDocEvent($eventName, $model, array $changes)
    {
        $id = $this->modelId($model);
        if ($id === null) {
            return;
        }

        $this->publish($eventName, $model, 'doc', $id, $changes, array('docId' => $id));
    }
}
