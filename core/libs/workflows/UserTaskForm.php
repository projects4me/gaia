<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * The form of a 'User task': the fields of the trigger record its assignee
 * fills in, each required or not. Configured as `fields`, a list of
 * `{field, required}`; kept on the actor step as JSON (`form`) so the
 * completion is checked against the form the task was given.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class UserTaskForm
{
    /**
     * @var bool[] Whether each field is required, by field name, in form order.
     */
    private $fields;

    /**
     * @param bool[] $fields
     */
    private function __construct(array $fields)
    {
        $this->fields = $fields;
    }

    /**
     * What is wrong with the shape of a `fields` setting, or null when it is a
     * non-empty list of `{field, required}` with each field once.
     *
     * @param  string $name  The setting's name, for the message.
     * @param  mixed  $value
     * @return string|null
     */
    public static function error($name, $value)
    {
        if (!is_array($value) || $value === [] || array_keys($value) !== range(0, count($value) - 1)) {
            return "config.{$name} must be a non-empty list of {field, required}.";
        }
        $seen = [];
        foreach ($value as $i => $entry) {
            if (!is_array($entry) || array_diff(array_keys($entry), ['field', 'required'])) {
                return "config.{$name}[{$i}] must be {field, required}.";
            }
            if (!isset($entry['field']) || !is_string($entry['field']) || trim($entry['field']) === '') {
                return "config.{$name}[{$i}].field must name a field.";
            }
            if (array_key_exists('required', $entry) && !is_bool($entry['required'])) {
                return "config.{$name}[{$i}].required must be true or false.";
            }
            $field = trim($entry['field']);
            if (isset($seen[$field])) {
                return "config.{$name} lists {$field} twice.";
            }
            $seen[$field] = true;
        }

        return null;
    }

    /**
     * The form a `fields` setting asks for on a record of the model.
     *
     * @param  mixed    $value     The `fields` setting.
     * @param  string   $model     The record's model, e.g. Issue.
     * @param  array    $fields    The model's fields, name => editor type (ModelFieldTypes).
     * @param  string[] $forbidden Fields no form may ask for: secure ones and those other steps own.
     * @return self
     * @throws WorkflowStepException When the setting is malformed or names a field the record has not or may not take.
     */
    public static function fromConfig($value, $model, array $fields, array $forbidden)
    {
        $error = self::error('fields', $value);
        if ($error !== null) {
            throw new WorkflowStepException($error);
        }
        $form = [];
        foreach ($value as $entry) {
            $field = trim($entry['field']);
            if (in_array($field, $forbidden, true)) {
                throw new WorkflowStepException("A user task cannot ask for {$model}.{$field}.");
            }
            if (!array_key_exists($field, $fields)) {
                throw new WorkflowStepException("A {$model} has no field {$field}.");
            }
            $form[$field] = !empty($entry['required']);
        }

        return new self($form);
    }

    /**
     * The form kept on an actor step.
     *
     * @param  string|null $json
     * @return self
     */
    public static function fromJson($json)
    {
        $entries = is_string($json) ? json_decode($json, true) : null;
        $form = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (is_array($entry) && isset($entry['field']) && is_string($entry['field'])) {
                $form[$entry['field']] = !empty($entry['required']);
            }
        }

        return new self($form);
    }

    /**
     * The form as kept on an actor step.
     *
     * @return string
     */
    public function toJson()
    {
        $entries = [];
        foreach ($this->fields as $field => $required) {
            $entries[] = ['field' => $field, 'required' => $required];
        }

        return json_encode($entries);
    }

    /**
     * The values a completion carries, checked against the form: only its
     * fields, each a plain value, every required one filled in.
     *
     * @param  mixed $values field => value.
     * @return array
     * @throws ActorStepRefusal 422 when they don't fit the form.
     */
    public function values($values)
    {
        if ($values === null) {
            $values = [];
        }
        if (!is_array($values) || ($values !== [] && array_keys($values) === range(0, count($values) - 1))) {
            throw new ActorStepRefusal('values must be an object of field => value.', 422);
        }
        $unknown = array_diff(array_map('strval', array_keys($values)), array_keys($this->fields));
        if ($unknown) {
            throw new ActorStepRefusal('The task\'s form has no field ' . implode(', ', $unknown) . '.', 422);
        }
        foreach ($values as $field => $value) {
            if ($value !== null && !is_scalar($value)) {
                throw new ActorStepRefusal("values.{$field} must be a plain value.", 422);
            }
        }
        $missing = [];
        foreach ($this->fields as $field => $required) {
            $value = isset($values[$field]) ? $values[$field] : null;
            if ($required && ($value === null || (is_string($value) && trim($value) === ''))) {
                $missing[] = $field;
            }
        }
        if ($missing) {
            throw new ActorStepRefusal('The task needs ' . implode(', ', $missing) . '.', 422);
        }

        return $values;
    }
}
