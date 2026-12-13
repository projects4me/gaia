<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\AgentMemory\AgentStateRules;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Applies {@see AgentStateRules} to every write of a working state, so REST, workflows and the system all get them.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class agentstateBehavior extends Behavior implements BehaviorInterface
{
    /**
     * Returning false from a before* event cancels the save.
     *
     * @param  string         $eventType
     * @param  ModelInterface $model
     * @return mixed
     */
    public function notify($eventType, ModelInterface $model)
    {
        if ($eventType === 'beforeValidationOnCreate') {
            return $this->report($model, $this->rules()->checkCreate($model, $this->writerId()));
        }
        if ($eventType === 'beforeValidationOnUpdate') {
            // A delete is a soft-delete update: people with the project permission may delete a state (it makes the
            // agent start the subject afresh), so the writer and version rules apply to edits only.
            if (!empty($model->isDeleting)) {
                return true;
            }
            return $this->report(
                $model,
                $this->rules()->checkUpdate($model, $model->getSnapshotData(), $this->writerId())
            );
        }
    }

    /**
     * @param  ModelInterface $model
     * @param  array|null     $problem [field, message]
     * @return bool
     */
    protected function report($model, $problem)
    {
        if ($problem === null) {
            return true;
        }
        $model->appendMessage(new Message($problem[1], $problem[0], 'InvalidValue'));

        return false;
    }

    /**
     * The signed-in user; null outside a request.
     *
     * @return string|null
     */
    protected function writerId()
    {
        global $currentUser;

        return isset($currentUser->id) && $currentUser->id !== '' ? (string) $currentUser->id : null;
    }

    /**
     * @return AgentStateRules
     */
    protected function rules()
    {
        return new AgentStateRules();
    }
}
