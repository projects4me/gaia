<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Libraries\Conversations\ThreadRecords;
use Gaia\Libraries\Conversations\ThreadRoomRules;
use Gaia\Libraries\Utils\AdvisoryLock;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * Guards a conversation room's type (see {@see ThreadRoomRules}). On create
 * it checks the room and sets directKey for a direct room, whatever the
 * request sent; a direct room's check runs under the pair's lock. On update
 * the type and the other person cannot change and directKey keeps its
 * stored value. The save must run in a transaction (see
 * Conversationroom::save).
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class conversationRoomBehavior extends Behavior implements BehaviorInterface
{
    /**
     * @var ThreadRoomRules|null
     */
    private $rules;

    /**
     * @var callable|null function (ModelInterface $model, string $name): void
     */
    private $lock;

    /**
     * @param array                $options
     * @param ThreadRoomRules|null $rules
     * @param callable|null        $lock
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
        $type = (string) $model->readAttribute('roomType');
        if ($type === '') {
            // Required-field validation reports the missing value.
            return true;
        }

        $creatorId = (string) $model->readAttribute('createdUser');
        $projectId = (string) $model->readAttribute('projectId');
        $directUserId = (string) $model->readAttribute('directUserId');
        if ($type === ThreadRoomRules::DIRECT && $directUserId !== '' && $directUserId !== $creatorId) {
            $this->lock($model, ThreadRoomRules::lockName(
                $projectId,
                ThreadRoomRules::directKey($creatorId, $directUserId)
            ));
        }

        $result = $this->rules()->checkCreate([
            'roomType' => $type,
            'subject' => $model->readAttribute('subject'),
            'projectId' => $projectId,
            'directUserId' => $directUserId,
        ], $creatorId);
        if ($result['error'] !== null) {
            $model->appendMessage(new Message($result['error'], $result['field'], 'InvalidValue'));
            return false;
        }

        if ($type === ThreadRoomRules::DIRECT) {
            // The subject column is required; a direct room stores it empty.
            $model->writeAttribute('subject', '');
        } else {
            $model->writeAttribute('directUserId', null);
        }
        $model->writeAttribute('directKey', $result['directKey']);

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
            'roomType' => $model->readAttribute('roomType'),
            'directUserId' => $model->readAttribute('directUserId'),
            'subject' => $model->readAttribute('subject'),
        ]);
        if ($result['error'] !== null) {
            $model->appendMessage(new Message($result['error'], $result['field'], 'InvalidValue'));
            return false;
        }

        if (array_key_exists('directKey', $snapshot)) {
            $model->writeAttribute('directKey', $snapshot['directKey']);
        }

        return true;
    }

    /**
     * @return ThreadRoomRules
     */
    private function rules()
    {
        if ($this->rules === null) {
            $this->rules = new ThreadRoomRules(new ThreadRecords());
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
