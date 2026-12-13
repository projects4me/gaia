<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Utils;

/**
 * Saves a model and runs the work that must commit with the save (the
 * outbox rows of its trigger events, PP-001) in one transaction on the
 * model's write connection: both commit, or both roll back when the save
 * fails or either throws. Inside a caller's open transaction it joins it and
 * leaves the commit or rollback to the caller.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Utils
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransactionalSave
{
    /**
     * @param  \Phalcon\Mvc\ModelInterface $model
     * @param  array|null                  $value   What to save; null saves the assigned values.
     * @param  callable                    $onSaved Given the saved model, inside the transaction.
     * @return bool Whether the model saved; false rolls back.
     * @throws \Throwable What the save or $onSaved threw, after rolling back.
     */
    public function save($model, ?array $value, callable $onSaved): bool
    {
        $work = function () use ($model, $value, $onSaved) {
            $saved = (bool) ($value === null ? $model->save() : $model->save($value));
            if ($saved) {
                $onSaved($model);
            }

            return $saved;
        };

        $connection = $model->getWriteConnection();
        if ($connection->isUnderTransaction()) {
            return $work();
        }

        return (new TransactionScope($connection))->run($work, function ($saved) {
            return $saved;
        });
    }
}
