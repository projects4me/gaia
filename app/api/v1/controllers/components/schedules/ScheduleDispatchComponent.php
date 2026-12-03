<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Schedules;

use Gaia\Libraries\Schedules\ScheduleDispatcher;
use Gaia\Libraries\Schedules\ScheduleRegistry;
use Gaia\Libraries\Schedules\ScheduleSlot;
use Phalcon\Events\Event;

/**
 * Runs the registered handler once a schedule tick is persisted and records
 * the outcome on the tick. A duplicate slot is refused before it is saved, so
 * it never reaches this component. The response stays 201 whatever the handler
 * does (Schedules D-001).
 *
 * @package Gaia\MVC\REST\Controllers\Components\Schedules
 */
class ScheduleDispatchComponent
{
    /**
     * @var ScheduleDispatcher|null
     */
    private $dispatcher;

    /**
     * @param ScheduleDispatcher|null $dispatcher for tests; null builds it from the registry and settings
     */
    public function __construct($dispatcher = null)
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The persisted tick.
     * @return void
     */
    public function afterCreate(Event $event, $controller, $model)
    {
        $slot = ScheduleSlot::parse($model->slot);
        if ($slot === null) {
            return;
        }
        try {
            $status = $this->dispatcher()->dispatch((string) $model->name, $slot);
            $model->status = $status;
            if ($model->save() === false) {
                error_log('schedule dispatch: could not record the outcome of a tick');
            }
        } catch (\Throwable $e) {
            // Side effects fail open: the tick is already persisted, the response stays 201.
            error_log('schedule dispatch: ' . get_class($e));
        }
    }

    /**
     * @return ScheduleDispatcher
     */
    private function dispatcher(): ScheduleDispatcher
    {
        if ($this->dispatcher === null) {
            global $settings;
            $seconds = (int) ($settings->schedules->handlerDeadlineSeconds ?? ScheduleDispatcher::DEFAULT_DEADLINE_SECONDS);
            $this->dispatcher = new ScheduleDispatcher(new ScheduleRegistry(), $seconds);
        }

        return $this->dispatcher;
    }
}
