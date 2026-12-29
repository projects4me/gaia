<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Integrations\ConnectorNotFound;
use Gaia\Libraries\Integrations\OptionListRequest;
use Gaia\Libraries\Integrations\OptionListStatus;
use Gaia\Libraries\Workspaces\WorkspaceAdmin;
use Gaia\MVC\Models\Integrationconnection;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior checks a request for a field's choices as it is created (Integrations D-026): the caller must be a
 * workspace admin as for writing a connection (403), `connectionId` must name an existing connection, and OptionListRequest
 * must accept the operation, field and context (422). The row is stored `pending` with no result, for the job to fill. An
 * option list is never changed by a request.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class integrationoptionlistBehavior extends Behavior implements BehaviorInterface
{
    public const NOT_ALLOWED = 'Only a workspace admin may list the choices of integration connection fields.';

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
        $operation = $this->text($model->operation ?? null);
        $field = $this->text($model->field ?? null);
        if ($operation === '' || $field === '') {
            return $this->reject($model, $operation === '' ? 'operation' : 'field', 'operation and field are required');
        }
        $context = $model->context ?? null;
        if (is_string($context)) {
            $context = $context === '' ? [] : json_decode($context, true);
        } elseif ($context === null) {
            $context = [];
        }
        $problem = $this->problem($connection, $operation, $field, $context);
        if ($problem !== null) {
            return $this->reject($model, 'field', $problem);
        }
        $model->connectionId = $connectionId;
        $model->operation = $operation;
        $model->field = $field;
        $model->context = json_encode((object) $context);
        $model->status = OptionListStatus::PENDING;
        $model->options = null;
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
     * @param  string                $operation
     * @param  string                $field
     * @param  mixed                 $context
     * @return string|null The problem with the request, or null when it is valid.
     */
    protected function problem($connection, $operation, $field, $context)
    {
        try {
            return (new OptionListRequest())->problem(
                $connection->connectorKey,
                $connection->connectorVersion,
                $operation,
                $field,
                $context
            );
        } catch (ConnectorNotFound $unknown) {
            return 'The connector of this connection is not registered.';
        }
    }

    /**
     * An option list is never changed by a request.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function beforeValidationOnUpdate($model)
    {
        return $this->reject($model, 'id', 'An integration option list cannot be changed.');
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
