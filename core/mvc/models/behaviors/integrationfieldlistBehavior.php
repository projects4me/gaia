<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Integrations\ConnectorNotFound;
use Gaia\Libraries\Integrations\FieldListRequest;
use Gaia\Libraries\Integrations\OptionListStatus;
use Gaia\Libraries\Workspaces\WorkspaceAdmin;
use Gaia\MVC\Models\Integrationconnection;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior checks a request for a trigger's custom fields as it is created (Integrations D-029): the caller must
 * be a workspace admin as for writing a connection (403), `connectionId` must name an existing connection, and
 * FieldListRequest must accept the event type (422): the connector lists custom fields and declares the trigger. The row
 * is stored `pending` with no result, for the job to fill. A field list is never changed by a request.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class integrationfieldlistBehavior extends Behavior implements BehaviorInterface
{
    public const NOT_ALLOWED = 'Only a workspace admin may list the custom fields of integration connections.';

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
        $connectionId = $this->text($model->connectionId ?? null);
        $connection = $connectionId === '' ? null : $this->findConnection($connectionId);
        if (!$connection) {
            return $this->reject($model, 'connectionId', 'connectionId must be the id of an existing integration connection');
        }
        $eventType = $this->text($model->eventType ?? null);
        if ($eventType === '') {
            return $this->reject($model, 'eventType', 'eventType is required');
        }
        $problem = $this->problem($connection, $eventType);
        if ($problem !== null) {
            return $this->reject($model, 'eventType', $problem);
        }
        $model->connectionId = $connectionId;
        $model->eventType = $eventType;
        $model->status = OptionListStatus::PENDING;
        $model->fields = null;
        $model->truncated = 0;
        $model->error = null;
        $model->finishedAt = null;
        $model->deleted = 0;

        return true;
    }

    /**
     * @return void
     * @throws Access When the caller is not a workspace admin.
     */
    protected function authorize()
    {
        if (!WorkspaceAdmin::isCaller()) {
            throw new Access(self::NOT_ALLOWED);
        }
    }

    /**
     * @param  string $connectionId
     * @return Integrationconnection|null
     */
    protected function findConnection($connectionId)
    {
        return Integrationconnection::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $connectionId],
        ]) ?: null;
    }

    /**
     * @param  Integrationconnection $connection
     * @param  string                $eventType
     * @return string|null The problem with the request, or null when it is valid.
     */
    protected function problem($connection, $eventType)
    {
        try {
            return (new FieldListRequest())->problem($connection->connectorKey, $connection->connectorVersion, $eventType);
        } catch (ConnectorNotFound $unknown) {
            return 'The connector of this connection is not registered.';
        }
    }

    /**
     * A field list is never changed by a request.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        return $this->reject($model, 'id', 'An integration field list cannot be changed.');
    }

    /**
     * @param  mixed $value
     * @return string
     */
    private function text($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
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
