<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\Models\Behaviors;

use Gaia\Exception\Access;
use Gaia\Libraries\Integrations\ConnectionCredentials;
use Gaia\Libraries\Integrations\ConnectionFields;
use Gaia\Libraries\Integrations\ConnectionStatus;
use Gaia\Libraries\Integrations\ConnectionTestStatus;
use Gaia\Libraries\Integrations\ConnectorRegistry;
use Gaia\Libraries\Integrations\Execution\CircuitBreaker;
use Gaia\Libraries\Integrations\IssuedHookSecrets;
use Gaia\Libraries\Integrations\Webhooks\RemoteWebhookInvalidation;
use Gaia\Libraries\Workspaces\WorkspaceAdmin;
use Gaia\MVC\Models\Integrationconnection;
use Gaia\MVC\Models\Integrationconnectiontest;
use Gaia\MVC\Models\User;
use Gaia\MVC\Models\Workspace;
use Phalcon\Di\Di;
use Phalcon\Messages\Message;
use Phalcon\Mvc\ModelInterface;
use Phalcon\Mvc\Model\BehaviorInterface;
use Phalcon\Mvc\Model\Behavior;

use function Gaia\Libraries\Utils\create_guid;

/**
 * This behavior checks an integration connection as it is saved (Integrations D-003):
 *
 * - writing one (create, update, delete) needs `workspace.update` on top of the integrationconnection action
 *   (403, the workspace-admin rule of Workflows D-005);
 * - the workspace exists and, with the connector key and version, never changes (422); the key and version must be
 *   registered in ConnectorRegistry (422);
 * - `name` is set and unique in the workspace; `status` is a ConnectionStatus (active by default); `ownerId` is an
 *   existing user (the caller by default);
 * - `config` and `credentials` are JSON objects that match the connector's described fields (ConnectionFields);
 * - each secret is encrypted on its own and an empty one keeps the stored value (ConnectionCredentials), before
 *   auditBehavior records the change, so audits only hold ciphertext;
 * - a connection the circuit breaker disabled is set active only after a successful test (422, checkReenable);
 * - `serviceUserId` is set by the server (Integrations D-004): a new id on create, and on the first update of a
 *   connection that has none; it never changes after that (422). IntegrationServiceUserComponent creates the user.
 * - `hookSecret` holds the hash of the webhook URL's secret (HookSecret, Integrations D-007): a new one is made on
 *   create, and on an update whose request asked for a reset (IntegrationconnectionController marks it in
 *   IssuedHookSecrets for `PATCH /integrationconnection/<id>` with `hookSecret: null`). Any other change to it is
 *   refused (422), so no save issues a secret that no response shows. The plain secret is kept in IssuedHookSecrets
 *   for the response, which shows it once. A reset marks the connection's remote webhooks failed
 *   (RemoteWebhookInvalidation, Integrations D-016), since their callback URLs hold the old secret.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Behavior
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class integrationconnectionBehavior extends Behavior implements BehaviorInterface
{
    public const NOT_ALLOWED = 'Only a workspace admin may change integration connections.';
    public const REENABLE_NEEDS_TEST = 'A connection the system disabled after repeated failures can only leave disabled after a successful test that finished since.';
    public const HOOK_SECRET_RESET_ONLY = 'hookSecret can only be reset, with PATCH /api/v1/integrationconnection/<id> and hookSecret: null; the new webhook URL is returned once.';

    private ?ConnectorRegistry $registry;
    private ?ConnectionCredentials $credentials;
    private ?IssuedHookSecrets $hookSecrets;

    /**
     * @param ConnectorRegistry|null $registry Injected in tests; the DI's connectorRegistry when null
     * @param ConnectionCredentials|null $credentials Injected in tests
     * @param IssuedHookSecrets|null $hookSecrets Injected in tests; the DI's issuedHookSecrets when null
     */
    public function __construct(?ConnectorRegistry $registry = null, ?ConnectionCredentials $credentials = null, ?IssuedHookSecrets $hookSecrets = null)
    {
        $this->registry = $registry;
        $this->credentials = $credentials;
        $this->hookSecrets = $hookSecrets;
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
     * @throws Access
     */
    protected function beforeValidationOnCreate($model)
    {
        $this->authorize();
        $workspaceId = trim((string) $model->readAttribute('workspaceId'));
        if ($workspaceId === '' || !$this->workspaceExists($workspaceId)) {
            return $this->reject($model, 'workspaceId', 'workspaceId must be the id of an existing workspace');
        }
        $model->writeAttribute('workspaceId', $workspaceId);
        if (!$this->checkConnector($model)) {
            return false;
        }
        $model->writeAttribute('serviceUserId', create_guid());
        $model->writeAttribute('status', $model->readAttribute('status') ?: ConnectionStatus::ACTIVE);
        if ($model->readAttribute('failureStreak') === null || $model->readAttribute('failureStreak') === '') {
            $model->writeAttribute('failureStreak', 0);
        }
        $this->keepCircuit($model, []);

        if (!$this->checkOwner($model, true) || !$this->checkSettings($model, [])) {
            return false;
        }
        // Issued last, so a refused create leaves no plain secret waiting for a response.
        $model->writeAttribute('hookSecret', $this->hookSecrets()->issue((string) $model->readAttribute('id')));

        return true;
    }

    /**
     * A soft delete is an update too, so it passes the same check.
     *
     * @param  ModelInterface $model
     * @return bool
     * @throws Access
     */
    protected function beforeValidationOnUpdate($model)
    {
        $this->authorize();
        $snapshot = $model->getSnapshotData();
        $snapshot = is_array($snapshot) ? $snapshot : [];
        if (!empty($model->isDeleting)) {
            return true;
        }
        foreach (['workspaceId' => 'workspace', 'connectorKey' => 'connector key', 'connectorVersion' => 'connector version'] as $field => $label) {
            if (isset($snapshot[$field]) && (string) $snapshot[$field] !== (string) $model->readAttribute($field)) {
                return $this->reject($model, $field, "The {$label} of a connection cannot be changed.");
            }
        }
        if (!$this->checkServiceUser($model, $snapshot)) {
            return false;
        }
        $this->keepCircuit($model, $snapshot);
        if (!$this->checkReenable($model, $snapshot)) {
            return false;
        }

        $reset = $this->hookSecrets()->isResetRequested((string) $model->readAttribute('id'));
        if (!$this->checkHookSecret($model, $snapshot, $reset) || !$this->checkOwner($model, false) || !$this->checkSettings($model, $snapshot)) {
            return false;
        }
        // Issued last, so a refused update leaves no plain secret waiting for a response.
        if ($reset) {
            $model->writeAttribute('hookSecret', $this->hookSecrets()->issue((string) $model->readAttribute('id')));
        }

        return true;
    }

    /**
     * After a hook-secret reset, the connection's remote webhooks no longer reach Gaia (Integrations D-016).
     *
     * @param  ModelInterface $model
     * @return void
     */
    protected function afterUpdate($model)
    {
        $id = (string) $model->readAttribute('id');
        if (empty($model->isDeleting) && $this->hookSecrets()->isResetRequested($id)) {
            $this->webhookInvalidation()->afterSecretReset($id);
        }
    }

    /**
     * @return RemoteWebhookInvalidation
     */
    protected function webhookInvalidation(): RemoteWebhookInvalidation
    {
        return new RemoteWebhookInvalidation();
    }

    /**
     * The circuit fields are the system's (Integrations D-009): a save keeps the stored ones, and a new connection
     * starts closed, whatever the request sent.
     *
     * @param  ModelInterface $model
     * @param  array          $snapshot The stored row; empty on create
     * @return void
     */
    protected function keepCircuit($model, array $snapshot)
    {
        $defaults = [
            'circuitState' => CircuitBreaker::CLOSED, 'circuitOpenedAt' => null, 'circuitRetryAt' => null, 'circuitOpenings' => 0,
            'disabledReason' => null, 'disabledAt' => null,
        ];
        foreach ($defaults as $field => $default) {
            $model->writeAttribute($field, array_key_exists($field, $snapshot) ? $snapshot[$field] : $default);
        }
    }

    /**
     * A connection the circuit breaker disabled (disabledReason circuit) leaves `disabled` only after a test that
     * succeeded since (422), and doing so closes its circuit, resets its streak and clears the reason, so the saved
     * connection releases its key and its held jobs run (Integrations D-009).
     *
     * @param  ModelInterface $model
     * @param  array          $snapshot The stored row
     * @return bool
     */
    protected function checkReenable($model, array $snapshot)
    {
        if (($snapshot['disabledReason'] ?? null) !== CircuitBreaker::DISABLED_BY_CIRCUIT
            || $model->readAttribute('status') === ConnectionStatus::DISABLED
        ) {
            return true;
        }
        if (!$this->testedSince((string) $model->readAttribute('id'), $snapshot['disabledAt'] ?? null)) {
            return $this->reject($model, 'status', self::REENABLE_NEEDS_TEST);
        }
        $reset = [
            'failureStreak' => 0, 'circuitState' => CircuitBreaker::CLOSED, 'circuitOpenedAt' => null,
            'circuitRetryAt' => null, 'circuitOpenings' => 0, 'disabledReason' => null, 'disabledAt' => null,
        ];
        foreach ($reset as $field => $value) {
            $model->writeAttribute($field, $value);
        }

        return true;
    }

    /**
     * Whether any test of the connection passed after $since.
     *
     * @param  string      $connectionId
     * @param  string|null $since        When the connection was disabled
     * @return bool
     */
    protected function testedSince($connectionId, $since)
    {
        $tests = Integrationconnectiontest::find([
            'conditions' => 'connectionId = :id: AND deleted = false AND status = :passed:',
            'bind' => ['id' => $connectionId, 'passed' => ConnectionTestStatus::PASSED],
        ]);
        foreach ($tests as $test) {
            if (empty($test->finishedAt)) {
                continue;
            }
            if ($since === null || strtotime($test->finishedAt . ' UTC') > strtotime($since . ' UTC')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored hash must come back unchanged, unless the request asked for a reset and sends null.
     *
     * @param  ModelInterface $model
     * @param  array          $snapshot The stored row
     * @param  bool           $reset    Whether this request asked for a reset of this connection's secret
     * @return bool
     */
    protected function checkHookSecret($model, array $snapshot, $reset)
    {
        $sent = $model->readAttribute('hookSecret');
        if ($reset ? ($sent === null || $sent === '') : (string) $sent === (string) ($snapshot['hookSecret'] ?? '')) {
            return true;
        }

        return $this->reject($model, 'hookSecret', self::HOOK_SECRET_RESET_ONLY);
    }

    /**
     * The service user id never changes once set; a connection saved before it had one gets one now.
     *
     * @param  ModelInterface $model
     * @param  array          $snapshot The stored row
     * @return bool
     */
    protected function checkServiceUser($model, array $snapshot)
    {
        $stored = (string) ($snapshot['serviceUserId'] ?? '');
        if ($stored === '') {
            $model->writeAttribute('serviceUserId', create_guid());
            return true;
        }
        if ($stored !== (string) $model->readAttribute('serviceUserId')) {
            return $this->reject($model, 'serviceUserId', 'The service user of a connection cannot be changed.');
        }

        return true;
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
     * The key and version are registered.
     *
     * @param  ModelInterface $model
     * @return bool
     */
    protected function checkConnector($model)
    {
        $key = $model->readAttribute('connectorKey');
        $version = $model->readAttribute('connectorVersion');
        if (!is_string($key) || !$this->registry()->has($key)) {
            return $this->reject($model, 'connectorKey', 'connectorKey must be the key of a registered connector');
        }
        if (!is_string($version) || $version === '' || !$this->registry()->has($key, $version)) {
            return $this->reject($model, 'connectorVersion', "connectorVersion must be a registered version of connector {$key}: " . implode(', ', $this->registry()->versions($key)) . '.');
        }

        return true;
    }

    /**
     * Name, status, configuration and credentials.
     *
     * @param  ModelInterface $model
     * @param  array          $snapshot The stored row; empty on create
     * @return bool
     */
    protected function checkSettings($model, array $snapshot)
    {
        $name = trim((string) $model->readAttribute('name'));
        if ($name === '') {
            return $this->reject($model, 'name', 'name is required');
        }
        if (mb_strlen($name) > 100) {
            return $this->reject($model, 'name', 'name must be 100 characters or fewer');
        }
        $model->writeAttribute('name', $name);
        if ($this->nameTaken((string) $model->readAttribute('workspaceId'), $name, (string) $model->readAttribute('id'))) {
            return $this->reject($model, 'name', "A connection named {$name} already exists in this workspace");
        }
        if (!ConnectionStatus::isKnown($model->readAttribute('status'))) {
            return $this->reject($model, 'status', 'status must be one of ' . implode(', ', ConnectionStatus::ALL) . '.');
        }
        $streak = $model->readAttribute('failureStreak');
        if (!ctype_digit((string) $streak)) {
            return $this->reject($model, 'failureStreak', 'failureStreak must be a whole number of 0 or more');
        }
        if ($snapshot !== [] && json_encode($model->readAttribute('config')) === json_encode($snapshot['config'] ?? null) && json_encode($model->readAttribute('credentials')) === json_encode($snapshot['credentials'] ?? null)) {
            // Pausing, renaming or disabling must work even when the connector has since changed or gone.
            return true;
        }

        $config = ConnectionCredentials::decode($model->readAttribute('config'));
        if ($config === null) {
            return $this->reject($model, 'config', 'config must be a JSON object');
        }
        $submitted = ConnectionCredentials::decode($model->readAttribute('credentials'));
        $stored = ConnectionCredentials::decode($snapshot['credentials'] ?? null) ?? [];
        if ($submitted === null) {
            return $this->reject($model, 'credentials', 'credentials must be a JSON object');
        }
        try {
            $sealed = $this->credentials()->seal($submitted, $stored);
        } catch (\InvalidArgumentException $e) {
            return $this->reject($model, 'credentials', $e->getMessage());
        }

        $description = $this->registry()->get((string) $model->readAttribute('connectorKey'), (string) $model->readAttribute('connectorVersion'))->describe();
        $problem = (new ConnectionFields())->problem($description, $config, array_keys($sealed));
        if ($problem !== null) {
            return $this->reject($model, $problem[0], $problem[1]);
        }

        $model->writeAttribute('config', $config === [] ? '{}' : json_encode($config));
        $model->writeAttribute('credentials', $sealed === [] ? '{}' : json_encode($sealed));

        return true;
    }

    /**
     * An empty owner becomes the caller; a given one must be an existing user.
     *
     * @param  ModelInterface $model
     * @param  bool           $isCreate
     * @return bool
     */
    protected function checkOwner($model, $isCreate)
    {
        global $currentUser;

        $ownerId = trim((string) $model->readAttribute('ownerId'));
        if ($ownerId === '' && $isCreate && isset($currentUser->id)) {
            $model->writeAttribute('ownerId', (string) $currentUser->id);
            return true;
        }
        if ($ownerId === '') {
            return true;
        }

        return User::findFirst(['conditions' => 'id = :id: AND deleted = 0', 'bind' => ['id' => $ownerId]])
            ? true
            : $this->reject($model, 'ownerId', 'ownerId must be an existing user.');
    }

    /**
     * @param  string $workspaceId
     * @return bool
     */
    protected function workspaceExists($workspaceId)
    {
        return (bool) Workspace::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => $workspaceId],
        ]);
    }

    /**
     * @param  string $workspaceId
     * @param  string $name
     * @param  string $exceptId The connection being saved, empty on create
     * @return bool
     */
    protected function nameTaken($workspaceId, $name, $exceptId)
    {
        return (bool) Integrationconnection::findFirst([
            'conditions' => 'workspaceId = :workspaceId: AND name = :name: AND deleted = false AND id <> :id:',
            'bind' => ['workspaceId' => $workspaceId, 'name' => $name, 'id' => $exceptId],
        ]);
    }

    /**
     * @return IssuedHookSecrets
     */
    protected function hookSecrets(): IssuedHookSecrets
    {
        if ($this->hookSecrets === null) {
            $this->hookSecrets = Di::getDefault()->getShared(IssuedHookSecrets::SERVICE);
        }

        return $this->hookSecrets;
    }

    /**
     * @return ConnectorRegistry
     */
    protected function registry(): ConnectorRegistry
    {
        if ($this->registry === null) {
            $this->registry = Di::getDefault()->getShared(ConnectorRegistry::SERVICE);
        }

        return $this->registry;
    }

    /**
     * @return ConnectionCredentials
     */
    protected function credentials(): ConnectionCredentials
    {
        if ($this->credentials === null) {
            $this->credentials = new ConnectionCredentials();
        }

        return $this->credentials;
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
