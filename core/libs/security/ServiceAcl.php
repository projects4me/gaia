<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Security;

/**
 * The Acl of a request made with a service token (D-066): deny by default,
 * apart from RBAC roles and the resolution mode.
 *
 * A service has no user, so no role or permission row applies to it. An
 * action resource (`agent.get`) is allowed only when the model opted in for
 * that action and the client's kind (`ServiceAccess`) **and** the token's
 * scope covers it; a token whose scope names no permission covers nothing.
 * Authorization groups must be open to the service in the same way. Fields of
 * a resource the service may read are readable (secure fields are still
 * masked by the controller). Every denial is a 401.
 *
 * Membership record scopes do not apply (a service is a member of nothing);
 * a resource's optional service `filter` limits the rows instead.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ServiceAcl extends Acl
{
    /**
     * Error a service request gets for anything it may not reach.
     */
    public const ACCESS_DENIED_ERROR = 'Access Denied';

    /**
     * The service client's kind, e.g. runtime.
     *
     * @var string
     */
    protected $kind;

    /**
     * The resources' service opt-ins.
     *
     * @var ServiceAccess
     */
    protected $serviceAccess;

    /**
     * The calling service client's id, bound to a filter's `:serviceClientId:`.
     *
     * @var string
     */
    protected $clientId;

    /**
     * @param \Phalcon\Di\FactoryDefault $di
     * @param string                     $kind          The service client's kind.
     * @param ServiceAccess|null         $serviceAccess Read from the metadata manager when omitted.
     * @param string                     $clientId      The service client's id (oauth client_id).
     */
    public function __construct(\Phalcon\Di\FactoryDefault $di, $kind, ?ServiceAccess $serviceAccess = null, $clientId = '')
    {
        // The resolution mode governs role permissions, which never apply here:
        // keep whatever mode is current instead of resolving or changing it.
        parent::__construct($di, self::$resolutionMode);
        $this->kind = (string) $kind;
        $this->clientId = (string) $clientId;
        $this->serviceAccess = $serviceAccess ?? new ServiceAccess($di->get('metaManager'));
    }

    /**
     * A permission map borrows role permissions, which never apply to a
     * service: a service reaches a resource only through that resource's own
     * `acl.service` opt-in, scope and fields (D-066, D-075).
     *
     * @param  string $modelName
     * @param  string $action
     * @return string[]|null always null: services ignore permission maps
     */
    protected function getActionPermissions($modelName, $action)
    {
        return null;
    }

    /**
     * No user, so no permissions to load.
     *
     * @param  string|null $userId
     * @return void
     */
    protected function loadPermissions($userId)
    {
        $this->userId = null;
        $this->accessibleProjectIds = [];
    }

    /**
     * A service token must carry a scope that covers the resource; an unscoped
     * token reaches nothing.
     *
     * @param  string $resourceName
     * @return bool
     */
    protected function isTokenScopeCovering($resourceName)
    {
        if ($this->tokenScope === null || !$this->tokenScope->isScoped()) {
            return false;
        }

        // An action the resource grants only through a dedicated scope word
        // needs exactly that word (D-068).
        $parts = explode('.', (string) $resourceName);
        if (count($parts) === 2) {
            $requiredScope = $this->serviceAccess->requiredScope(ucfirst($parts[0]), $parts[1], $this->kind);
            if ($requiredScope !== null) {
                return $this->tokenScope->names($requiredScope);
            }
        }

        return $this->tokenScope->covers($resourceName);
    }

    /**
     * Whether the model opted in for the action and this service kind.
     * Field resources (`agent.name.get`) follow their module's action; a
     * field write also needs the field among the resource's service `fields`.
     *
     * @param  string $resourceName `{module}.{action}` or `{module}.{field}.{action}`
     * @return bool
     */
    protected function isResourceAllowed($resourceName)
    {
        $parts = explode('.', (string) $resourceName);
        if (count($parts) < 2 || $parts[0] === '') {
            return false;
        }

        $modelName = ucfirst($parts[0]);
        $action = end($parts);
        if (!$this->serviceAccess->allows($modelName, $action, $this->kind)) {
            return false;
        }

        if (count($parts) === 3 && in_array($action, ServiceAccess::FIELD_WRITE_ACTIONS, true)) {
            return $this->serviceAccess->allowsFieldWrite($modelName, $parts[1], $this->kind);
        }

        return true;
    }

    /**
     * A system field stays hidden from a service unless the resource opens it
     * to the service's kind for the action (D-072).
     *
     * @param  string $modelName
     * @param  string $field
     * @param  string $action
     * @return bool
     */
    protected function isSystemField($modelName, $field, $action = 'get')
    {
        return parent::isSystemField($modelName, $field, $action)
            && !$this->serviceAccess->opensSystemField($modelName, $field, $action, $this->kind);
    }

    /**
     * Only stored role grants count as explicit field writes; a service has none.
     *
     * @param  string $modelName
     * @param  string $field
     * @return bool
     */
    protected function isFieldWriteExplicitlyAllowed($modelName, $field)
    {
        return false;
    }

    /**
     * A service create has no record filter to bound it, so it writes only
     * the fields listed in the resource's service `fields` (D-076): linkage
     * ids, structural fields and nested relationship payloads that are not
     * listed are dropped. Other actions keep the user rules.
     *
     * @param  string $modelName
     * @param  array  $payload
     * @param  string $action
     * @return array
     */
    public function authorizeWritableFields($modelName, array $payload, $action)
    {
        if ($action !== 'create') {
            return parent::authorizeWritableFields($modelName, $payload, $action);
        }

        $filtered = [];
        foreach ($payload as $field => $value) {
            if ($this->isSystemField($modelName, $field, $action)) {
                continue;
            }
            if ($this->isFieldActionAllowed($modelName, $field, $action)) {
                $filtered[$field] = $value;
            }
        }

        return $filtered;
    }

    /**
     * Membership record scopes (project.get 0/1/2) are for users.
     *
     * @param  string $resourceName
     * @return bool
     */
    public function isScopedResource($resourceName)
    {
        return false;
    }

    /**
     * `acl.users` closes a model to users and agents only (D-077); a service
     * is held to the model's `acl.service` opt-in instead.
     *
     * @param  string      $modelName
     * @param  string|null $action
     * @return bool
     */
    protected function isModelClosedToActor($modelName, $action = null)
    {
        return false;
    }

    /**
     * Authorization groups must be open to the service too (D-066), unless
     * the resource's `acl.service` sets `ignoreGroups` (D-072).
     *
     * @param  string $modelName
     * @return array
     */
    protected function getAuthorizationGroups($modelName)
    {
        if ($this->serviceAccess->ignoresGroups($modelName, $this->kind)) {
            return [];
        }

        return parent::getAuthorizationGroups($modelName);
    }

    /**
     * Membership record scopes do not apply to services.
     *
     * @param  string $modelName
     * @return array|null
     */
    protected function resolveRecordScopeBinding($modelName)
    {
        return null;
    }

    /**
     * Limit the rows to the model's service filter, if it declares one.
     *
     * @param  string $modelName
     * @param  array  $params
     * @return void
     */
    public function applyRecordScope($modelName, array &$params)
    {
        $filter = $this->serviceAccess->recordFilter($modelName, $this->kind);
        if ($filter !== null) {
            $params['aclWhere'] = '(' . $filter . ')';
            $params['aclBind'] = $this->filterBind($filter);
        }
    }

    /**
     * An update by a service must target a record inside the model's filter
     * (a write action is open only with one, see `ServiceAccess::allows()`).
     *
     * @param  string      $modelName
     * @param  array       $attributes
     * @param  string|null $existingId
     * @return void
     * @throws \Gaia\Exception\UnAuthorized
     */
    public function assertWriteInScope($modelName, array $attributes, $existingId = null)
    {
        if ($existingId === null || (string) $existingId === '') {
            $this->denyAccess("Access denied: a service may only change an existing {$modelName}");
        }

        $this->assertRecordIdInScope($modelName, $existingId);
    }

    /**
     * A service create is in scope when the model opens create to the
     * service's kind (D-076); a new row has no filter to match yet.
     *
     * @param  string $modelName
     * @param  array  $attributes
     * @return void
     * @throws \Gaia\Exception\UnAuthorized
     */
    public function assertCreateInScope($modelName, array $attributes)
    {
        if (!$this->serviceAccess->allows($modelName, 'create', $this->kind)) {
            $this->denyAccess("Access denied: a service may not create {$modelName}");
        }
    }

    /**
     * A row a service creates records the calling client's oauth client id in
     * `serviceClientId` when the model declares that field, whatever the body
     * says (D-076).
     *
     * @param  string $modelName
     * @param  array  $attributes
     * @return array
     */
    public function stampCreate($modelName, array $attributes)
    {
        if ($this->serviceAccess->recordsClient($modelName)) {
            $attributes[\Gaia\Libraries\Meta\ServiceCreate::CLIENT_FIELD] = (string) $this->clientId;
        }

        return $attributes;
    }

    /**
     * Deny a record outside the model's service filter (or missing, when the
     * model has a filter).
     *
     * @param  string $modelName
     * @param  string $recordId
     * @return void
     * @throws \Gaia\Exception\UnAuthorized
     */
    public function assertRecordIdInScope($modelName, $recordId)
    {
        $filter = $this->serviceAccess->recordFilter($modelName, $this->kind);
        if ($filter === null) {
            return;
        }

        if (!$this->recordMatchesFilter($modelName, (string) $recordId, $filter)) {
            $this->denyAccess("Access denied: {$modelName} {$recordId} is outside the service filter");
        }
    }

    /**
     * Whether the record exists and matches the filter.
     *
     * @param  string $modelName
     * @param  string $recordId
     * @param  string $filter
     * @return bool
     */
    protected function recordMatchesFilter($modelName, $recordId, $filter)
    {
        $row = $this->di->get('modelsManager')->createBuilder()
            ->columns(['COUNT(*) AS matches'])
            ->from([$modelName => 'Gaia\\MVC\\Models\\' . $modelName])
            ->where("{$modelName}.id = :recordId:", ['recordId' => $recordId])
            ->andWhere('(' . $filter . ')', $this->filterBind($filter))
            ->getQuery()
            ->getSingleResult();

        return $row !== null && (int) $row->matches > 0;
    }

    /**
     * The bind values a filter uses: the calling client's id when it names
     * `:serviceClientId:`, nothing otherwise (an unused bind is an error).
     *
     * @param  string $filter
     * @return array
     */
    protected function filterBind($filter)
    {
        $placeholder = ':' . ServiceAccess::CLIENT_PARAM . ':';
        if (strpos((string) $filter, $placeholder) === false) {
            return [];
        }

        return [ServiceAccess::CLIENT_PARAM => $this->clientId];
    }

    /**
     * Log the detail and answer 401: a service token is either allowed
     * through an opt-in or not authorized at all.
     *
     * @param  string $detail
     * @return void
     * @throws \Gaia\Exception\UnAuthorized
     */
    protected function denyAccess($detail)
    {
        global $logger;

        if (isset($logger)) {
            $logger->warning('Service request: ' . $detail);
        }

        throw new \Gaia\Exception\UnAuthorized(self::ACCESS_DENIED_ERROR);
    }
}
