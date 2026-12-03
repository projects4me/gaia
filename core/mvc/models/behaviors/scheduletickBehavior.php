<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Schedules\ScheduleRegistry;
use Gaia\Libraries\Schedules\ScheduleSlot;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior checks a new schedule tick (Schedules D-001): its name must be
 * a schedule of the registry (app/metadata/schedules.php), and its slot an ISO
 * 8601 date and time on the schedule's interval, which is stored in UTC. A new
 * tick is always `received`, whatever the request sent.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class scheduletickBehavior extends Behavior implements BehaviorInterface
{
    /**
     * The status of a tick just recorded.
     */
    public const STATUS_RECEIVED = 'received';

    /**
     * The registry the names are checked against; null reads the registry file.
     *
     * @var ScheduleRegistry|null
     */
    private $registry;

    /**
     * @param array                 $options
     * @param ScheduleRegistry|null $registry for tests; null reads the registry file
     */
    public function __construct(array $options = [], ?ScheduleRegistry $registry = null)
    {
        parent::__construct($options);
        $this->registry = $registry;
    }

    /**
     * Returning false from a before* event cancels the save.
     *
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
     */
    protected function beforeValidationOnCreate($model)
    {
        $registry = $this->registry ?? new ScheduleRegistry();
        $name = $model->name;
        if (!$registry->has($name)) {
            return $this->reject($model, 'name', 'name must be one of the schedules: ' . implode(', ', $registry->names()));
        }

        $slot = ScheduleSlot::parse($model->slot);
        if ($slot === null) {
            return $this->reject($model, 'slot', 'slot must be an ISO 8601 date and time, e.g. 2026-12-03T10:00:00Z');
        }
        $interval = $registry->interval($name);
        if (!ScheduleSlot::isOnInterval($slot, $interval)) {
            return $this->reject($model, 'slot', "slot must be on the {$interval}-second interval of {$name}");
        }

        $model->slot = $slot->format(ScheduleSlot::STORAGE_FORMAT);
        $model->status = self::STATUS_RECEIVED;

        return true;
    }

    /**
     * Add a validation message and cancel the save.
     *
     * @param  ModelInterface $model
     * @param  string         $field
     * @param  string         $message
     * @return bool
     */
    private function reject($model, $field, $message)
    {
        $model->appendMessage(new Message($message, $field, 'InvalidValue'));
        return false;
    }
}
