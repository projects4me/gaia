<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Clock\ClockSubscribers;
use Gaia\Libraries\Schedules\ScheduleSlot;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior checks a clock tick before it is recorded (Schedules D-002):
 * the subscriber must be one of config/clock.php, the sequence a whole number
 * from 0, the interval a whole number of seconds from 1 and `at` an ISO 8601
 * date and time, which is stored in UTC. The sequence and interval are cast to
 * integers for the upsert.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class clocktickBehavior extends Behavior implements BehaviorInterface
{
    /**
     * The largest value an int column holds.
     */
    private const MAX_INT = 2147483647;

    /**
     * The subscribers the names are checked against; null reads the config.
     *
     * @var ClockSubscribers|null
     */
    private $subscribers;

    /**
     * @param array                 $options
     * @param ClockSubscribers|null $subscribers for tests; null reads the config
     */
    public function __construct(array $options = [], ?ClockSubscribers $subscribers = null)
    {
        parent::__construct($options);
        $this->subscribers = $subscribers;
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
        $subscribers = $this->subscribers ?? new ClockSubscribers();
        if (!$subscribers->has($model->readAttribute('subscriber'))) {
            return $this->reject($model, 'subscriber', 'subscriber must be one of: ' . implode(', ', $subscribers->names()));
        }

        $sequence = self::wholeNumber($model->readAttribute('sequence'), 0);
        if ($sequence === null) {
            return $this->reject($model, 'sequence', 'sequence must be a whole number from 0');
        }

        $interval = self::wholeNumber($model->readAttribute('intervalSeconds'), 1);
        if ($interval === null) {
            return $this->reject($model, 'intervalSeconds', 'intervalSeconds must be a whole number of seconds from 1');
        }

        $at = ScheduleSlot::parse($model->readAttribute('at'));
        if ($at === null) {
            return $this->reject($model, 'at', 'at must be an ISO 8601 date and time, e.g. 2026-12-14T18:00:00.000Z');
        }

        $model->sequence = $sequence;
        $model->intervalSeconds = $interval;
        $model->at = $at->format(ScheduleSlot::STORAGE_FORMAT);

        return true;
    }

    /**
     * The value as an integer from $min up to the int column's limit, or null.
     * JSON integers and strings of digits are accepted.
     *
     * @param  mixed $value
     * @param  int   $min
     * @return int|null
     */
    private static function wholeNumber($value, int $min)
    {
        if (is_string($value) && preg_match('/^\d{1,10}$/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > self::MAX_INT) {
            return null;
        }

        return $value;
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
