<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Runtime\PostgresJobQueue;
use Gaia\Libraries\Runtime\RuntimeConfig;
use Gaia\Libraries\Schedules\ScheduleSlot;
use Gaia\Libraries\Schedules\ScheduleTickEnqueuer;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior queues the schedule.handler job of a tick just inserted
 * (Schedules D-001), on the tick's write connection and inside the transaction
 * Scheduletick::save runs the insert in, so the tick and its job commit or roll
 * back together (PP-001). A failure to queue throws: the insert rolls back and
 * the request reports the error.
 *
 * The atomicity comes from Scheduletick::save, which opens (or joins) the
 * transaction: create the tick through save(), not create(). In the model's
 * metadata this behaviour stays after scheduletickBehavior (which refuses an
 * invalid slot with a 422) and dateCreatedBehavior.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class scheduletickJobBehavior extends Behavior implements BehaviorInterface
{
    /**
     * @var ScheduleTickEnqueuer|null
     */
    private $enqueuer;

    /**
     * @param array                     $options
     * @param ScheduleTickEnqueuer|null $enqueuer for tests; null queues on the tick's write connection
     */
    public function __construct(array $options = [], ?ScheduleTickEnqueuer $enqueuer = null)
    {
        parent::__construct($options);
        $this->enqueuer = $enqueuer;
    }

    /**
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     */
    public function notify($eventType, ModelInterface $model)
    {
        if ($eventType === 'afterCreate') {
            $this->afterCreate($model);
        }
    }

    /**
     * @param  ModelInterface $model
     * @return void
     * @throws \Throwable When the job could not be queued
     */
    protected function afterCreate($model)
    {
        $slot = ScheduleSlot::parse((string) $model->slot);
        if ($slot === null) {
            throw new \UnexpectedValueException('A recorded tick has no valid slot; its job cannot be queued.');
        }
        $this->enqueuer($model)->enqueue((string) $model->name, $slot);
    }

    /**
     * @param  ModelInterface $model
     * @return ScheduleTickEnqueuer
     */
    private function enqueuer($model): ScheduleTickEnqueuer
    {
        if ($this->enqueuer !== null) {
            return $this->enqueuer;
        }

        return new ScheduleTickEnqueuer(
            new PostgresJobQueue($model->getWriteConnection(), RuntimeConfig::fromSettings())
        );
    }
}
