<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * An action of the `internal_write` side-effect class: it changes or creates
 * one record. A subclass validates its settings and plans the change; this
 * class applies the plan (run) or reports it as a diff (preview). Both start
 * from the same plan, so a preview fails with the errors a run would raise
 * while checking its settings. Errors raised only when the record is saved
 * (model validation, the user's rights on the record) are not previewed.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
abstract class InternalWriteAction extends WorkflowAction
{
    /**
     * Shown in a preview in place of a secure field's value.
     */
    public const MASK = '***';

    /**
     * Field names whose values a preview never shows.
     */
    private const SECURE_FIELD = '/password|secret|token|apikey|settingvalue/i';

    /**
     * Validates the settings and plans the change, writing nothing.
     *
     * @param  array      $config
     * @param  RunContext $context
     * @return array {model: string, record: ?object (null when creating), values: array, userId: ?string (null when updating)}
     * @throws WorkflowStepException
     */
    abstract protected function plan(array $config, RunContext $context);

    /**
     * {@inheritdoc}
     */
    public function run(array $config, RunContext $context)
    {
        $plan = $this->plan($config, $context);
        if ($plan['record'] !== null) {
            return $this->updateSubject($plan['record'], $plan['values'], $context);
        }

        return $this->createRecord($plan['model'], $plan['values'], $plan['userId'], $context);
    }

    /**
     * {@inheritdoc}
     */
    public function preview(array $config, RunContext $context)
    {
        $plan = $this->plan($config, $context);
        $record = $plan['record'];

        $fields = [];
        foreach ($plan['values'] as $field => $after) {
            $before = $record === null ? null : $record->readAttribute($field);
            $secure = preg_match(self::SECURE_FIELD, $field) === 1;
            $fields[$field] = [
                'before' => $secure ? self::MASK : $before,
                'after' => $secure ? self::MASK : $after,
            ];
        }

        return [
            'model' => $plan['model'],
            'id' => $record === null ? 'new' : (string) $record->readAttribute('id'),
            'fields' => $fields,
        ];
    }

    /**
     * A plan to change the record.
     *
     * @param  \Phalcon\Mvc\ModelInterface $record
     * @param  array                       $values
     * @return array
     */
    protected function updatePlan($record, array $values)
    {
        return [
            'model' => $this->records->modelName($record),
            'record' => $record,
            'values' => $values,
            'userId' => null,
        ];
    }

    /**
     * A plan to create a record as the user.
     *
     * @param  string $model
     * @param  array  $values
     * @param  string $userId
     * @return array
     */
    protected function createPlan($model, array $values, $userId)
    {
        return ['model' => $model, 'record' => null, 'values' => $values, 'userId' => $userId];
    }
}
