<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Integrations\ConnectionTestStatus;
use Gaia\Libraries\Workspaces\WorkspaceAdmin;
use Gaia\MVC\Models\Integrationconnection;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior checks a connection test as it is created (Integrations D-004): only `connectionId` is taken from the
 * request; it must name an existing connection, and the caller must be a workspace admin as for writing a connection
 * (403). The row is stored `queued` with no result, for the job to fill. A test is never changed by a request.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class integrationconnectiontestBehavior extends Behavior implements BehaviorInterface
{
    public const NOT_ALLOWED = 'Only a workspace admin may test integration connections.';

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
     * @throws Access When the caller is not a workspace admin.
     */
    protected function beforeValidationOnCreate($model)
    {
        $this->authorize();
        $connectionId = is_scalar($model->connectionId ?? null) ? trim((string) $model->connectionId) : '';
        if ($connectionId === '' || !$this->connectionExists($connectionId)) {
            return $this->reject($model, 'connectionId', 'connectionId must be the id of an existing integration connection');
        }
        $model->connectionId = $connectionId;
        $model->status = ConnectionTestStatus::QUEUED;
        $model->message = null;
        $model->missingScopes = null;
        $model->finishedAt = null;
        $model->deleted = 0;

        return true;
    }

    /**
     * A test is never changed by a request.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        return $this->reject($model, 'id', 'An integration connection test cannot be changed.');
    }

    /**
     * @return void
     * @throws Access
     */
    protected function authorize()
    {
        if (!WorkspaceAdmin::isCaller()) {
            throw new Access(self::NOT_ALLOWED);
        }
    }

    /**
     * @param  string $connectionId
     * @return bool
     */
    protected function connectionExists($connectionId)
    {
        return (bool) Integrationconnection::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $connectionId],
        ]);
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
