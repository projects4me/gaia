<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Integrations\ConnectorNotFound;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\RegistersWebhooks;
use Gaia\Libraries\Integrations\Webhooks\CallbackUrl;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookRows;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookStatus;
use Gaia\Libraries\Utils\SettingsCipher;
use Gaia\Libraries\Workspaces\WorkspaceAdmin;
use Gaia\MVC\Models\Integrationconnection;
use Gaia\MVC\Models\Integrationwebhook;
use Phalcon\Di\Di;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

/**
 * This behavior checks a webhook registered on a connection's remote system as it is saved (Integrations D-016):
 *
 * - creating or deleting one needs `workspace.update`, as writing a connection does (403, Integrations D-003);
 * - on create only `connectionId`, `scope` and `callbackUrl` are taken from the request: the connection must exist,
 *   the scope is set (255 characters at most) and unique among the connection's webhooks, and the callback URL is the
 *   connection's hook URL with its current secret (CallbackUrl, 422), and the connection's connector implements
 *   RegistersWebhooks (422, Integrations D-017). `workspaceId` is the connection's; the row starts `pending` with no
 *   remote id, error or handshake secret;
 * - a delete does not delete the row: it marks it `removing`, and the remove job queued with it deletes the webhook
 *   on the remote and then soft-deletes the row (Integrations D-017);
 * - any other update is the system's (the registering job, or a hook-secret reset through
 *   RemoteWebhookInvalidation): the connection, workspace, scope and callback URL never change, the status is a
 *   RemoteWebhookStatus (422), and a changed `handshakeSecret` is encrypted with SettingsCipher before auditBehavior
 *   records it, so audits only hold ciphertext.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class integrationwebhookBehavior extends Behavior implements BehaviorInterface
{
    public const NOT_ALLOWED = 'Only a workspace admin may change integration webhooks.';
    public const SCOPE_MAX = 255;
    public const CANNOT_REGISTER = "The connection's connector cannot register webhooks on its remote system.";

    private ?SettingsCipher $cipher;

    /**
     * @param SettingsCipher|null $cipher Injected in tests; SettingsCipher::fromConfig() when null
     */
    public function __construct(?SettingsCipher $cipher = null)
    {
        $this->cipher = $cipher;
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
     * @throws Access When the caller is not a workspace admin.
     */
    protected function beforeValidationOnCreate($model)
    {
        $this->authorize();
        $connectionId = $this->text($model->readAttribute('connectionId'));
        $connection = $connectionId === '' ? null : $this->connection($connectionId);
        if ($connection === null) {
            return $this->reject($model, 'connectionId', 'connectionId must be the id of an existing integration connection');
        }
        // The ACL scope check ran against the body's workspaceId: refuse one that is not the connection's.
        $workspaceId = $this->text($model->readAttribute('workspaceId'));
        if ($workspaceId !== '' && $workspaceId !== (string) $connection['workspaceId']) {
            return $this->reject($model, 'workspaceId', "workspaceId must be the connection's workspace");
        }
        $scope = $this->text($model->readAttribute('scope'));
        if ($scope === '') {
            return $this->reject($model, 'scope', 'scope is required: the id of the remote object the webhook watches');
        }
        if (mb_strlen($scope) > self::SCOPE_MAX) {
            return $this->reject($model, 'scope', 'scope must be ' . self::SCOPE_MAX . ' characters or fewer');
        }
        $callbackUrl = $this->text($model->readAttribute('callbackUrl'));
        $problem = CallbackUrl::problem($callbackUrl, $connectionId, $connection['hookSecret']);
        if ($problem !== null) {
            return $this->reject($model, 'callbackUrl', $problem);
        }
        if ($this->scopeTaken($connectionId, $scope)) {
            return $this->reject($model, 'scope', 'This connection already has a webhook for scope ' . $scope . '.');
        }
        if (!$this->registersWebhooks($connection)) {
            return $this->reject($model, 'connectionId', self::CANNOT_REGISTER);
        }

        $values = [
            'connectionId' => $connectionId,
            'workspaceId' => $connection['workspaceId'],
            'scope' => $scope,
            'callbackUrl' => $callbackUrl,
            'status' => RemoteWebhookStatus::PENDING,
            'remoteWebhookId' => null,
            'error' => null,
            'handshakeSecret' => null,
        ];
        foreach ($values as $field => $value) {
            $model->writeAttribute($field, $value);
        }

        return true;
    }

    /**
     * A delete is a request's and needs the workspace-admin right; it keeps the row and marks it `removing` for the
     * remove job (the job soft-deletes it without this behaviour). Any other update is the system's (the remote
     * register job, RemoteWebhookInvalidation). That is safe only because the resource routes no PATCH or PUT: routing
     * one would make status and handshakeSecret client-writable, so it must add its own guard.
     *
     * @param  ModelInterface $model
     * @return bool
     * @throws Access When a non-admin deletes a webhook.
     */
    protected function beforeValidationOnUpdate($model)
    {
        if (!empty($model->isDeleting)) {
            $this->authorize();
            // Wait for a register job holding the row (D-018), so the status changes after its remote id is stored.
            $this->lockForStatusChange($model);
            $model->writeAttribute('deleted', 0);
            $model->writeAttribute('status', RemoteWebhookStatus::REMOVING);
            return true;
        }
        $snapshot = $model->getSnapshotData();
        $snapshot = is_array($snapshot) ? $snapshot : [];
        foreach (['connectionId', 'workspaceId', 'scope', 'callbackUrl'] as $field) {
            if (array_key_exists($field, $snapshot) && (string) $snapshot[$field] !== (string) $model->readAttribute($field)) {
                return $this->reject($model, $field, "The {$field} of an integration webhook cannot be changed.");
            }
        }
        if (!RemoteWebhookStatus::isKnown($model->readAttribute('status'))) {
            return $this->reject($model, 'status', 'status must be one of ' . implode(', ', RemoteWebhookStatus::ALL) . '.');
        }
        $secret = $model->readAttribute('handshakeSecret');
        if ($secret !== null && $secret !== '' && (string) $secret !== (string) ($snapshot['handshakeSecret'] ?? '')
            && !SettingsCipher::isEncrypted($secret)
        ) {
            $model->writeAttribute('handshakeSecret', $this->cipher()->encrypt((string) $secret));
        }

        return true;
    }

    /**
     * @param  ModelInterface $model
     * @return void
     */
    protected function lockForStatusChange($model)
    {
        (new RemoteWebhookRows($model->getWriteConnection()))->lockForStatusChange((string) $model->readAttribute('id'));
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
     * The live connection's workspace, stored hook-secret hash and connector, or null when there is none.
     *
     * @param  string $connectionId
     * @return array|null ['workspaceId' => string, 'hookSecret' => string|null, 'connectorKey' => string,
     *                    'connectorVersion' => string]
     */
    protected function connection($connectionId)
    {
        $connection = Integrationconnection::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $connectionId],
        ]);
        if (!$connection) {
            return null;
        }

        return [
            'workspaceId' => (string) $connection->workspaceId,
            'hookSecret' => $connection->hookSecret === null ? null : (string) $connection->hookSecret,
            'connectorKey' => (string) $connection->connectorKey,
            'connectorVersion' => (string) $connection->connectorVersion,
        ];
    }

    /**
     * @param  array $connection What connection() found
     * @return bool Whether the connection's connector is registered and implements RegistersWebhooks
     */
    protected function registersWebhooks(array $connection)
    {
        try {
            $connector = Di::getDefault()->getShared(ConnectorRegistry::SERVICE)
                ->get($connection['connectorKey'], $connection['connectorVersion']);
        } catch (ConnectorNotFound $missing) {
            return false;
        }

        return $connector instanceof RegistersWebhooks;
    }

    /**
     * @param  string $connectionId
     * @param  string $scope
     * @return bool
     */
    protected function scopeTaken($connectionId, $scope)
    {
        return (bool) Integrationwebhook::findFirst([
            'conditions' => 'connectionId = :connectionId: AND scope = :scope: AND deleted = false',
            'bind' => ['connectionId' => $connectionId, 'scope' => $scope],
        ]);
    }

    /**
     * @return SettingsCipher
     */
    protected function cipher(): SettingsCipher
    {
        if ($this->cipher === null) {
            $this->cipher = SettingsCipher::fromConfig();
        }

        return $this->cipher;
    }

    /**
     * @param  mixed $value
     * @return string
     */
    private function text($value)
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
