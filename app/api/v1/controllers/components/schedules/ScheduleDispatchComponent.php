<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Schedules;

use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Schedules\ScheduleSlot;
use Gaia\Libraries\Schedules\ScheduleTickEnqueuer;
use Gaia\Libraries\Utils\TransactionScope;
use Phalcon\Events\Event;

/**
 * Queues the handler job once a schedule tick is persisted (Schedules D-001): a tick only records the time and
 * notifies, the durable runtime's worker runs the handler and records done or failed on the tick. A duplicate slot is
 * refused before it is saved, so it never reaches this component and queues nothing. The response stays 201 whatever
 * happens here.
 *
 * @package Gaia\MVC\REST\Controllers\Components\Schedules
 */
class ScheduleDispatchComponent
{
    /**
     * @var ScheduleTickEnqueuer|null
     */
    private $enqueuer;

    /**
     * @var TransactionScope|null
     */
    private $scope;

    /**
     * @param ScheduleTickEnqueuer|null $enqueuer for tests; null builds it on the shared connection
     * @param TransactionScope|null     $scope    for tests; null uses the shared connection
     */
    public function __construct($enqueuer = null, $scope = null)
    {
        $this->enqueuer = $enqueuer;
        $this->scope = $scope;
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
            $this->scope()->run(function () use ($model, $slot) {
                return $this->enqueuer()->enqueue((string) $model->name, $slot);
            }, function () {
                return true;
            });
        } catch (\Throwable $e) {
            // Side effects fail open: the tick is already persisted, the response stays 201.
            error_log('schedule dispatch: ' . get_class($e));
            try {
                $model->status = 'failed';
                if ($model->save() === false) {
                    error_log('schedule dispatch: could not record the outcome of a tick');
                }
            } catch (\Throwable $inner) {
                error_log('schedule dispatch: could not record the outcome of a tick: ' . get_class($inner));
            }
        }
    }

    /**
     * @return ScheduleTickEnqueuer
     */
    private function enqueuer(): ScheduleTickEnqueuer
    {
        if ($this->enqueuer === null) {
            $this->enqueuer = new ScheduleTickEnqueuer(
                new PostgresJobQueue(\Phalcon\Di\Di::getDefault()->get('db'), RuntimeConfig::fromSettings())
            );
        }

        return $this->enqueuer;
    }

    /**
     * @return TransactionScope
     */
    private function scope(): TransactionScope
    {
        if ($this->scope === null) {
            $this->scope = new TransactionScope(\Phalcon\Di\Di::getDefault()->get('db'));
        }

        return $this->scope;
    }
}
