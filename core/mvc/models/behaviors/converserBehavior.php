<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Conversations\ParticipantRules;
use Gaia\Libraries\Conversations\ThreadRecords;
use Gaia\Libraries\Utils\AdvisoryLock;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Guards a converser, a participant of a chat room (see
 * {@see ParticipantRules}). On create it checks the participant under the
 * room's lock. On update the room and user cannot change. A direct room's
 * participants can't be deleted. The save must run in a transaction
 * (see Converser::save).
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class converserBehavior extends Behavior implements BehaviorInterface
{
    /**
     * @var ParticipantRules|null
     */
    private $rules;

    /**
     * @var callable|null function (ModelInterface $model, string $name): void
     */
    private $lock;

    /**
     * @param array                 $options
     * @param ParticipantRules|null $rules
     * @param callable|null         $lock
     */
    public function __construct(array $options = [], $rules = null, $lock = null)
    {
        parent::__construct($options);
        $this->rules = $rules;
        $this->lock = $lock;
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
        $roomId = (string) $model->readAttribute('chatRoomId');
        $userId = (string) $model->readAttribute('userId');
        if ($roomId === '' || $userId === '') {
            // Required-field validation reports the missing value.
            return true;
        }

        $this->lock($model, ParticipantRules::lockName($roomId));
        $result = $this->rules()->checkAdd($roomId, $userId);
        if ($result['error'] !== null) {
            $model->appendMessage(new Message($result['error'], $result['field'], 'InvalidValue'));
            return false;
        }

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        $snapshot = $model->getSnapshotData();
        if (!is_array($snapshot) || $snapshot === []) {
            return true;
        }

        $result = $this->rules()->checkUpdate($snapshot, [
            'chatRoomId' => $model->readAttribute('chatRoomId'),
            'userId' => $model->readAttribute('userId'),
        ]);
        if ($result['error'] !== null) {
            $model->appendMessage(new Message($result['error'], $result['field'], 'InvalidValue'));
            return false;
        }

        return true;
    }

    /**
     * Runs before softDeleteBehavior (listed after it in the metadata), so a
     * refusal stops the delete.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeDelete($model)
    {
        $error = $this->rules()->checkRemove((string) $model->readAttribute('chatRoomId'));
        if ($error !== null) {
            $model->appendMessage(new Message($error, 'chatRoomId', 'InvalidValue'));
            return false;
        }

        return true;
    }

    /**
     * @return ParticipantRules
     */
    private function rules()
    {
        if ($this->rules === null) {
            $this->rules = new ParticipantRules(new ThreadRecords());
        }

        return $this->rules;
    }

    /**
     * @param  ModelInterface $model
     * @param  string         $name
     * @return void
     */
    private function lock($model, $name)
    {
        if ($this->lock !== null) {
            call_user_func($this->lock, $model, $name);
            return;
        }

        (new AdvisoryLock($model->getWriteConnection()))->lock($name);
    }
}
