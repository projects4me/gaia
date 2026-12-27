<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior checks a runtime health report before it is recorded (Runtime D-020): only a service client reports
 * (the row is the caller's own, so a create without `serviceClientId` is refused), the two flags are booleans, the load
 * a number from 0, the cpu count a whole number from 1, the available memory a percentage and the running suites a list
 * of repository names, which is stored as JSON.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class runtimehealthBehavior extends Behavior implements BehaviorInterface
{
    /**
     * The most suites one report may list.
     */
    private const MAX_SUITES = 50;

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
        if ((string) $model->readAttribute('serviceClientId') === '') {
            return $this->reject($model, 'serviceClientId', 'only a runtime reports its health');
        }

        foreach (['dockerHealthy', 'gaiaReachable'] as $flag) {
            $value = self::flag($model->readAttribute($flag));
            if ($value === null) {
                return $this->reject($model, $flag, $flag . ' must be true or false');
            }
            $model->$flag = $value;
        }

        $load = self::number($model->readAttribute('load1'), 0, null);
        if ($load === null) {
            return $this->reject($model, 'load1', 'load1 must be a number from 0');
        }
        $model->load1 = $load;

        $cpus = self::number($model->readAttribute('cpuCount'), 1, 4096);
        if ($cpus === null || floor($cpus) != $cpus) {
            return $this->reject($model, 'cpuCount', 'cpuCount must be a whole number from 1');
        }
        $model->cpuCount = (int) $cpus;

        $mem = self::number($model->readAttribute('memAvailablePercent'), 0, 100);
        if ($mem === null) {
            return $this->reject($model, 'memAvailablePercent', 'memAvailablePercent must be a number from 0 to 100');
        }
        $model->memAvailablePercent = $mem;

        $suites = self::suites($model->readAttribute('runningSuites'));
        if ($suites === null) {
            return $this->reject($model, 'runningSuites', 'runningSuites must be a list of repository names');
        }
        $model->runningSuites = json_encode($suites);

        return true;
    }

    /**
     * @param  mixed $value
     * @return bool|null null when it is not a boolean
     */
    private static function flag($value)
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }
        if ($value === 0 || $value === '0' || $value === 'false') {
            return false;
        }

        return null;
    }

    /**
     * @param  mixed          $value
     * @param  int|float      $min
     * @param  int|float|null $max
     * @return float|null null when it is not a finite number in range
     */
    private static function number($value, $min, $max)
    {
        if (is_string($value) && is_numeric($value)) {
            $value = $value + 0;
        }
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        $value = (float) $value;
        if (!is_finite($value) || $value < $min || ($max !== null && $value > $max)) {
            return null;
        }

        return $value;
    }

    /**
     * @param  mixed $value a list, or its JSON; null and '' mean none
     * @return string[]|null null when it is not a list of short names
     */
    private static function suites($value)
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value) || count($value) > self::MAX_SUITES) {
            return null;
        }
        if ($value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
            return null;
        }
        foreach ($value as $name) {
            if (!is_string($name) || preg_match('/^[A-Za-z0-9._-]{1,50}$/D', $name) !== 1) {
                return null;
            }
        }

        return array_values(array_unique($value));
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
