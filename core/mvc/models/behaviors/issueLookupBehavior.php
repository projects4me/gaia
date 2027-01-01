<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Issues\IssueLookupRules;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Applies {@see IssueLookupRules} to every issue save, so REST, workflows and agents all store valid lookup fields
 * (Issues D-001). On create it fills the default priority and status, then checks every lookup field; on update it
 * checks only the lookup fields that changed, so an issue holding an old value can still be edited. A bad field
 * gets one message and cancels the save.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class issueLookupBehavior extends Behavior implements BehaviorInterface
{
    /**
     * @var IssueLookupRules|null
     */
    private $rules;

    /**
     * @param array                 $options
     * @param IssueLookupRules|null $rules
     */
    public function __construct(array $options = [], $rules = null)
    {
        parent::__construct($options);
        $this->rules = $rules;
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
        $projectId = (string) $model->readAttribute('projectId');
        $values = $this->read($model, IssueLookupRules::FIELDS);
        $given = $values + ['status' => $model->readAttribute('status')];
        foreach ($this->rules()->defaults($projectId, $given) as $field => $value) {
            $model->writeAttribute($field, $value);
            $values[$field] = $value;
        }

        return $this->check($model, $projectId, $values);
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        $values = $this->read($model, IssueLookupRules::FIELDS);
        $snapshot = $model->getSnapshotData();
        if (is_array($snapshot) && $snapshot !== []) {
            foreach ($values as $field => $value) {
                // A non-scalar value is never "unchanged": the rules refuse it with a message.
                $comparable = $value === null || is_scalar($value);
                if ($comparable && (string) ($snapshot[$field] ?? '') === (string) $value) {
                    unset($values[$field]);
                }
            }
        }

        return $this->check($model, (string) $model->readAttribute('projectId'), $values);
    }

    /**
     * @param  ModelInterface $model
     * @param  string         $projectId
     * @param  array          $values The fields to check.
     * @return bool
     */
    private function check($model, string $projectId, array $values)
    {
        if ($values === []) {
            return true;
        }
        $result = $this->rules()->check($projectId, $values);
        foreach ($result['errors'] as $field => $message) {
            $model->appendMessage(new Message($message, $field, 'InvalidValue'));
        }
        if ($result['errors'] !== []) {
            return false;
        }
        foreach ($result['values'] as $field => $value) {
            $model->writeAttribute($field, $value);
        }

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @param  string[]       $fields
     * @return array
     */
    private function read($model, array $fields)
    {
        $values = [];
        foreach ($fields as $field) {
            $values[$field] = $model->readAttribute($field);
        }

        return $values;
    }

    /**
     * @return IssueLookupRules
     */
    private function rules()
    {
        return $this->rules ?? ($this->rules = new IssueLookupRules());
    }
}
