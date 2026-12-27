<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Security;

use Gaia\MVC\Models\Permission;
use Gaia\MVC\Models\Project;
use Gaia\Libraries\Utils\Util;
use Gaia\Core\MVC\Models\Query\CountParam;
use Gaia\Core\MVC\Models\Query\FieldListParam;

/**
 * RBAC/ACL policy layer for REST authorization.
 *
 * RestController wires HTTP context into this class. Permission owns loading
 * and storing effective permission rows. Acl only evaluates those rows — it
 * never keeps its own permission cache.
 *
 * Responsibilities:
 * - Ensure Permission has loaded the current user's effective grants
 * - Authorize direct model access including authorization groups (denial throws)
 * - Filter relationship aliases the user may not read (denial omits)
 * - Authorize related-resource routes (denial throws)
 * - Authorize and filter field-level ACL (`{module}.{field}.{action}`)
 * - Resolve the permission of a mapped action from the model's permission
 *   map (`acl.permissions`, D-075); unmapped actions need `{module}.{action}`
 * - Orchestrate record scopes (none/all/members); Project membership semantics
 *   live on {@see Project}
 *
 * @author  Rana Nouman <ranamnouman@gmail.com>
 * @package Core\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Acl
{
    /**
     * A permission is allowed when any applicable role grants it.
     */
    public const RESOLUTION_PERMISSIVE = 'permissive';

    /**
     * A permission is denied when any applicable role denies it.
     */
    public const RESOLUTION_RESTRICTIVE = 'restrictive';

    /**
     * Record scope: no access.
     */
    public const SCOPE_NONE = 0;

    /**
     * Record scope: all rows (org-wide).
     */
    public const SCOPE_ALL = 1;

    /**
     * Record scope: membership-filtered rows only.
     */
    public const SCOPE_MEMBERS = 2;

    /**
     * @var \Phalcon\Di\FactoryDefault
     */
    protected $di;

    /**
     * Strategy used to combine permission flags from multiple applicable roles,
     * resolve missing rows, and seed catalog defaults at role create.
     *
     * Default comes from `system.acl.resolutionMode` when constructed via
     * RestController. Selectable through the constructor or
     * setPermissionResolutionMode().
     *
     * @var string
     */
    protected static $resolutionMode = self::RESOLUTION_PERMISSIVE;

    /**
     * Fields the user may see after field ACL is applied.
     *
     * @var array
     */
    private $allowedFields = [];

    /**
     * User id whose permissions were loaded for this request.
     *
     * @var string|null
     */
    protected $userId = null;

    /**
     * Scope of the request's access token; narrows every action check (D-064).
     *
     * @var TokenScope|null
     */
    protected $tokenScope = null;

    /**
     * Cached membership project ids for the current user (members scope).
     *
     * @var array|null
     */
    protected $accessibleProjectIds = null;

    /**
     * The constructor of the Acl class.
     * 
     * @param \Phalcon\Di\FactoryDefault $di
     * @param string|null $resolutionMode Null resolves from system.acl.resolutionMode.
     */
    public function __construct(
        \Phalcon\Di\FactoryDefault $di,
        $resolutionMode = null
    ) {
        $this->di = $di;
        $this->setPermissionResolutionMode(
            $resolutionMode === null
                ? self::resolveConfiguredResolutionMode()
                : $resolutionMode
        );
    }

    /**
     * Read resolution mode from `system.acl.resolutionMode` (default permissive).
     *
     * @return string
     */
    public static function resolveConfiguredResolutionMode()
    {
        global $settings;

        $mode = self::RESOLUTION_PERMISSIVE;
        if (isset($settings['system']['acl']['resolutionMode'])) {
            $mode = (string) $settings['system']['acl']['resolutionMode'];
        }

        return self::normalizeResolutionMode($mode);
    }

    /**
     * Select how flags from multiple roles are combined / missing rows resolved.
     *
     * @param  string $resolutionMode
     * @return $this
     * @throws \InvalidArgumentException
     */
    public function setPermissionResolutionMode($resolutionMode)
    {
        self::$resolutionMode = self::normalizeResolutionMode($resolutionMode);
        return $this;
    }

    /**
     * @param  string $resolutionMode
     * @return string
     * @throws \InvalidArgumentException
     */
    public static function normalizeResolutionMode($resolutionMode)
    {
        $supportedModes = [
            self::RESOLUTION_PERMISSIVE,
            self::RESOLUTION_RESTRICTIVE,
        ];

        if (!in_array($resolutionMode, $supportedModes, true)) {
            throw new \InvalidArgumentException(
                "Unsupported ACL permission resolution mode: {$resolutionMode}"
            );
        }

        return $resolutionMode;
    }

    /**
     * Ensure Permission has loaded effective grants for the user.
     *
     * @param  string $userId
     * @return void
     */
    protected function loadPermissions($userId)
    {
        $this->userId = (string) $userId;
        $this->accessibleProjectIds = null;
        Permission::loadEffectivePermissions($userId);
    }

    /**
     * Load the actor's permissions without authorizing anything, for a caller
     * that asks this ACL for decisions about an actor other than the request's
     * (token introspection, D-085).
     *
     * @param  string|null $userId Null for a service (ServiceAcl)
     * @return $this
     */
    public function loadActor($userId)
    {
        $this->loadPermissions($userId);
        return $this;
    }

    /**
     * Load user action permissions and authorize a model action, including
     * every authorization group declared on that model.
     *
     * @param  string $resourceName e.g. issue.create
     * @param  string $userId
     * @param  string|null $modelAlias Model name for group checks (e.g. Issue)
     * @return $this
     * @throws \Gaia\Exception\Access
     */
    public function authorizeAction($resourceName, $userId, $modelAlias = null)
    {
        $this->loadPermissions($userId);

        if ($modelAlias !== null && $modelAlias !== '') {
            $action = $this->extractActionFromResourceName($resourceName);
            $this->checkModelAccess($modelAlias, $action);
            return $this;
        }

        $this->checkAccess($resourceName);
        return $this;
    }

    /**
     * Hold every later action check to the access token's scope (D-064).
     *
     * @param  TokenScope|null $tokenScope Null or unscoped leaves the ACL as is.
     * @return $this
     */
    public function setTokenScope(?TokenScope $tokenScope = null)
    {
        $this->tokenScope = $tokenScope;
        return $this;
    }

    /**
     * Whether the token scope (if any) covers an action resource.
     *
     * @param  string $resourceName
     * @return bool
     */
    protected function isTokenScopeCovering($resourceName)
    {
        return $this->tokenScope === null || $this->tokenScope->covers($resourceName);
    }

    /**
     * Return only relationship aliases the current user has access to.
     *
     * Related modules require `{module}.{action}` plus access to every
     * authorization group declared on that related module.
     *
     * @param  string $modelAlias
     * @param  array  $rels
     * @param  string $action
     * @return array
     */
    public function filterAuthorizedRelationships($modelAlias, array $rels, $action)
    {
        return array_filter($rels, function ($relName) use ($modelAlias, $action) {
            $relatedModelName = $this->getRelatedModelName($modelAlias, $relName);
            return $this->isModelActionAllowed($relatedModelName, $action);
        });
    }

    /**
     * Authorize `GET /resource/{id}/{relation}` as direct access to the related model.
     *
     * @param  string $modelAlias
     * @param  string $relation
     * @param  string $action
     * @throws \Gaia\Exception\Access
     */
    public function authorizeRelated($modelAlias, $relation, $action)
    {
        $relatedModelName = $this->getRelatedModelName($modelAlias, $relation);
        $this->checkModelAccess($relatedModelName, $action);
    }

    /**
     * Authorize related modules and fields actively referenced by query clauses.
     *
     * Unlike passive relationship inclusion, an unauthorized clause cannot be
     * safely omitted: doing so changes query semantics and can expose protected
     * values through result membership, ordering, or grouping. The whole
     * request is therefore denied before query construction.
     *
     * Related aliases require the same action on the related module
     * (`{module}.{action}`) plus that module's authorization groups.
     * Every referenced field (base or related) also requires `{module}.{field}.get`
     * (via isFieldActionAllowed, which includes the module prerequisite).
     *
     * Unknown aliases are left to normal query validation.
     *
     * @param  string $modelAlias
     * @param  string $action
     * @param  array  $clauses Supported keys: query, sort, groupBy, having, count.
     * @return void
     * @throws \Gaia\Exception\Access
     * @throws \Gaia\Exception\BadRequest When sort, groupBy or count is not a list of plain field names
     */
    public function authorizeClauseUsage($modelAlias, $action, array $clauses)
    {
        foreach ($this->getClauseFieldReferences($clauses, $modelAlias) as $reference) {
            $alias = $reference['alias'];
            $field = $reference['field'];
            $targetModel = $modelAlias;

            if ($alias !== $modelAlias) {
                $relMeta = $this->di->get('metaManager')->getRelationshipMeta(
                    $modelAlias,
                    $alias,
                    false
                );

                if (empty($relMeta)) {
                    continue;
                }

                $targetModel = $this->getRelatedModelName($modelAlias, $alias);
                if (!$this->isModelActionAllowed($targetModel, $action)) {
                    $this->denyAccess(
                        'Access denied to query criteria for '
                        . $this->describeActionResource($targetModel, $action)
                    );
                }
            }

            // System fields are not part of the API: a clause naming one fails like an unknown field (D-071).
            if ($this->isSystemField($targetModel, $field, 'get')) {
                throw new \Gaia\Exception\BadRequest('Invalid query: unknown field "' . $alias . '.' . $field . '".');
            }

            if (!$this->isFieldActionAllowed($targetModel, $field, 'get')) {
                $this->denyAccess(
                    'Access denied to query criteria for '
                    . $this->buildFieldResourceName($targetModel, $field, 'get')
                );
            }
        }
    }

    /**
     * Whether the user may perform a field action: module action prerequisite
     * plus `{module}.{field}.{action}`.
     *
     * @param  string $modelName
     * @param  string $field
     * @param  string $action get|create|update
     * @return bool
     */
    public function isFieldActionAllowed($modelName, $field, $action)
    {
        // No grant reaches a system field through the API (D-071).
        if ($this->isSystemField($modelName, $field, $action)) {
            return false;
        }

        // A computed field is read with its record and never written (Workspaces D-013).
        if ($this->isComputedField($modelName, $field)) {
            return $action === 'get' && $this->isModelActionAllowed($modelName, 'get');
        }

        if ($this->isStructuralField($modelName, $field)) {
            return true;
        }

        if (!$this->isModelActionAllowed($modelName, $action)) {
            return false;
        }

        // A mapped action opens every field with it: the resource has no field permissions of its own (D-075).
        if ($this->getActionPermissions($modelName, $action) !== null) {
            return true;
        }

        if ($this->isResourceAllowed(
            $this->buildFieldResourceName($modelName, $field, $action)
        )) {
            return true;
        }

        // Write + Read combo: an explicit field write grant implies read.
        // Missing write rows must not promote a denied/missing get (D-011).
        if ($action === 'get' && $this->isFieldWriteExplicitlyAllowed($modelName, $field)) {
            return true;
        }

        return false;
    }

    /**
     * Whether create or update for this field is explicitly allowed (allowed=1).
     * Missing rows do not count — only stored allow grants.
     *
     * @param  string $modelName
     * @param  string $field
     * @return bool
     */
    protected function isFieldWriteExplicitlyAllowed($modelName, $field)
    {
        foreach (['create', 'update'] as $writeAction) {
            $resourceName = $this->buildFieldResourceName($modelName, $field, $writeAction);
            if (!Permission::hasResource($resourceName)) {
                continue;
            }

            foreach (Permission::getPermissionsForResource($resourceName) as $permission) {
                if ($this->normalizeFlag($permission['allowed'] ?? null) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Drop denied SELECT columns; always keep id and linkage/join FKs.
     *
     * Column entries may be `field`, `Model.field`, `rel.field` or `alias.*`, each optionally `… AS alias`; a bare
     * field belongs to the base model. Any other form (an expression) is a BadRequest: it could read a denied or
     * system field the name check cannot see (agaia-4669). `alias.*` is kept: the response allow-list
     * (applyACLOnFields) drops its denied and system fields, as for the default select's `rel.*` columns.
     *
     * @param  string $modelAlias Base model alias for the query
     * @param  array  $fields
     * @param  string $action
     * @return array
     * @throws \Gaia\Exception\BadRequest When a column is not a field name
     */
    public function filterAuthorizedFields($modelAlias, array $fields, $action = 'get')
    {
        $filtered = [];

        foreach ($fields as $column) {
            if (is_string($column) && trim($column) === '') {
                continue;
            }

            $parsed = FieldListParam::selectColumn($column);
            if ($parsed['field'] === '*') {
                $filtered[] = $column;
                continue;
            }

            $targetModel = $this->resolveColumnModel($modelAlias, $parsed['alias'] ?? $modelAlias);
            if ($targetModel === null) {
                $filtered[] = $column;
                continue;
            }

            if ($this->isFieldActionAllowed($targetModel, $parsed['field'], $action)) {
                $filtered[] = $column;
            }
        }

        return array_values($filtered);
    }

    /**
     * Filter writable attributes in a create/update payload.
     *
     * Denied field attributes are discarded (not written). HTTP 403 is reserved
     * for module-level action denial, not field denial on write.
     *
     * @param  string $modelName
     * @param  array  $payload
     * @param  string $action create|update
     * @return array Payload with unauthorized fields removed
     */
    public function authorizeWritableFields($modelName, array $payload, $action)
    {
        $filtered = [];

        foreach ($payload as $field => $value) {
            // System fields are written by the system only; a user body cannot set them (D-071).
            if ($this->isSystemField($modelName, $field, $action)) {
                continue;
            }

            if ($field === 'id' || $this->isStructuralField($modelName, $field)) {
                $filtered[$field] = $value;
                continue;
            }

            // Nested relationship payloads are not scalar field attrs.
            if (is_array($value)) {
                $filtered[$field] = $value;
                continue;
            }

            if ($this->isFieldActionAllowed($modelName, $field, $action)) {
                $filtered[$field] = $value;
            }
            // else discard denied field — do not 403
        }

        return $filtered;
    }

    /**
     * Whether the user may perform an action on a model, including all of its
     * authorization groups (each group requires `{group}.get`).
     *
     * @param  string $modelName
     * @param  string $action
     * @return bool
     */
    public function isModelActionAllowed($modelName, $action)
    {
        if ($this->isModelClosedToActor($modelName, $action)) {
            return false;
        }

        if (!$this->isAnyActionResourceAllowed($this->buildActionResourceNames($modelName, $action))) {
            return false;
        }

        foreach ($this->getAuthorizationGroups($modelName) as $groupModel) {
            // A group's own get: a group cannot carry a permission map (D-075)
            if (!$this->isResourceAllowed($this->buildResourceName($groupModel, 'get'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Authorize a model action (and its groups), or throw if denied.
     *
     * @param  string $modelName
     * @param  string $action
     * @return bool
     * @throws \Gaia\Exception\Access
     */
    public function checkModelAccess($modelName, $action)
    {
        if ($this->isModelActionAllowed($modelName, $action)) {
            return true;
        }

        $this->denyAccess(
            'Access denied to ' . $this->describeActionResource($modelName, $action)
        );
    }

    /**
     * Whether the model is closed to this request's actor for the action. A
     * user or agent is refused a model whose metadata sets `acl.users` to
     * false (D-077), or an action missing from the list `acl.users` names
     * (`['get']` for a resource only services write, Agent runtime D-001),
     * even where no permission row exists and the resolution mode is
     * permissive.
     *
     * @param  string      $modelName
     * @param  string|null $action Null (no action known) counts as closed when `acl.users` is a list.
     * @return bool
     */
    protected function isModelClosedToActor($modelName, $action = null)
    {
        $metadata = $this->di->get('metaManager')->getModelMeta($modelName);
        if (!isset($metadata['acl']['users'])) {
            return false;
        }

        $users = $metadata['acl']['users'];
        if ($users === false) {
            return true;
        }

        if (!is_array($users)) {
            return false;
        }

        return $action === null || !in_array($action, $users, true);
    }

    /**
     * Authorization group model names declared on the given model.
     *
     * @param  string $modelName
     * @return array
     */
    protected function getAuthorizationGroups($modelName)
    {
        return $this->di->get('metaManager')->getModelGroups($modelName);
    }

    /**
     * Extract the action segment from a resource name (e.g. issue.get → get).
     *
     * @param  string $resourceName
     * @return string
     */
    protected function extractActionFromResourceName($resourceName)
    {
        $parts = explode('.', $resourceName, 2);
        return isset($parts[1]) ? $parts[1] : $resourceName;
    }

    /**
     * Log the denial detail and throw a generic access exception for the client.
     *
     * @param  string $detail
     * @return void
     * @throws \Gaia\Exception\Access
     */
    protected function denyAccess($detail)
    {
        global $logger;

        if (isset($logger)) {
            $logger->warning($detail);
        }

        throw new \Gaia\Exception\Access('Access Denied');
    }

    /**
     * The permissions that authorize an action on a model, any one of which
     * allows it: the ones its permission map names (D-075), else
     * `{model}.{action}` alone.
     *
     * @param  string $modelName
     * @param  string $action
     * @return string[] e.g. ['doc.get'] for a Docversionstate get
     */
    protected function buildActionResourceNames($modelName, $action)
    {
        $mapped = $this->getActionPermissions($modelName, $action);

        return $mapped ? $mapped : [$this->buildResourceName($modelName, $action)];
    }

    /**
     * Whether the actor holds at least one of the action resources and the
     * token scope (if any) covers that same one (D-064, D-075): a scope that
     * covers only a permission the actor lacks allows nothing.
     *
     * @param  string[] $resourceNames
     * @return bool
     */
    protected function isAnyActionResourceAllowed(array $resourceNames)
    {
        foreach ($resourceNames as $resourceName) {
            if ($this->isTokenScopeCovering($resourceName) && $this->isResourceAllowed($resourceName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The action's permissions for a denial log line, e.g. `doccontent.update or docassist.create`.
     *
     * @param  string $modelName
     * @param  string $action
     * @return string
     */
    protected function describeActionResource($modelName, $action)
    {
        return implode(' or ', $this->buildActionResourceNames($modelName, $action));
    }

    /**
     * The permissions a model's permission map names for an action, any one
     * of which allows it, or null when the action is not mapped (D-075).
     *
     * @param  string $modelName
     * @param  string $action
     * @return string[]|null
     */
    protected function getActionPermissions($modelName, $action)
    {
        return $this->di->get('metaManager')->getActionPermissions($modelName, $action);
    }

    /**
     * Build an action resource name from a module/model name and action.
     *
     * @param  string $moduleOrModel
     * @param  string $action
     * @return string e.g. issue.create
     */
    protected function buildResourceName($moduleOrModel, $action)
    {
        return strtolower($moduleOrModel) . '.' . $action;
    }

    /**
     * Extract field references from query clauses.
     *
     * Base-model fields appear as bare names (`subject`). Related fields use
     * relationship alias qualification (`project.name`). Legacy
     * `Model.field` against the base model alias is also accepted.
     *
     * @param  array  $clauses
     * @param  string $modelAlias Base model alias for bare field names
     * @return array
     */
    protected function getClauseFieldReferences(array $clauses, $modelAlias)
    {
        $references = [];
        $query = isset($clauses['query']) ? $clauses['query'] : '';

        if (is_string($query) && $query !== '') {
            $this->appendQueryClauseFieldReferences($references, $query, $modelAlias);
        }

        if (isset($clauses['having']) && $clauses['having'] !== '') {
            $having = is_array($clauses['having'])
                ? implode(' ', $clauses['having'])
                : (string) $clauses['having'];
            $this->appendQueryClauseFieldReferences($references, $having, $modelAlias);
        }

        // Sort, group and count name plain fields only; any other form is a BadRequest, never skipped (agaia-4669).
        $listFields = array_merge(
            FieldListParam::sortFields($clauses['sort'] ?? ''),
            FieldListParam::groupFields($clauses['groupBy'] ?? ''),
            (isset($clauses['count']) && $clauses['count'] !== '')
                ? [CountParam::parse($clauses['count'])->getField()]
                : []
        );

        foreach ($listFields as $token) {
            $this->appendClauseFieldToken($references, $token, $modelAlias);
        }

        return array_values($references);
    }

    /**
     * Parse parenthesized query/having substatements into field references.
     *
     * @param  array  $references
     * @param  string $statement
     * @param  string $modelAlias
     * @return void
     */
    protected function appendQueryClauseFieldReferences(&$references, $statement, $modelAlias)
    {
        if (!preg_match_all('@\(([^(]*?)\)@', $statement, $subMatches)) {
            return;
        }

        foreach ($subMatches[1] as $inner) {
            $inner = trim($inner);
            if ($inner === '') {
                continue;
            }

            // First token is the field: bare `subject` or qualified `rel.field`
            if (!preg_match(
                '/^([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?)/',
                $inner,
                $match
            )) {
                continue;
            }

            $this->appendClauseFieldToken($references, $match[1], $modelAlias);
        }
    }

    /**
     * Add a unique alias/field reference from a clause field token.
     *
     * @param  array  $references
     * @param  string $token Bare field or alias.field
     * @param  string $modelAlias
     * @return void
     */
    protected function appendClauseFieldToken(&$references, $token, $modelAlias)
    {
        if (strpos($token, '.') !== false) {
            list($alias, $field) = explode('.', $token, 2);
        } else {
            $alias = $modelAlias;
            $field = $token;
        }

        $key = $alias . '.' . $field;
        $references[$key] = [
            'alias' => $alias,
            'field' => $field,
        ];
    }

    /**
     * Authorize the action resource, or throw if denied.
     *
     * @param  string $resourceName e.g. issue.create
     * @return bool
     * @throws \Gaia\Exception\Access
     */
    public function checkAccess($resourceName)
    {
        if ($this->isActionAllowed($resourceName)) {
            return true;
        }

        $this->denyAccess("Access denied to {$resourceName}");
    }

    /**
     * Whether the actor may perform the action resource: the token scope
     * covers it (D-064) and the actor's permission rows allow it under the
     * resolution mode (D-014). The non-throwing form of `checkAccess()`.
     *
     * @param  string $resourceName e.g. issue.create
     * @return bool
     */
    public function isActionAllowed($resourceName)
    {
        return $this->isTokenScopeCovering($resourceName) && $this->isResourceAllowed($resourceName);
    }

    /**
     * Whether the action resource is allowed under the current resolution mode.
     *
     * Missing grants follow resolution mode: permissive allows, restrictive denies.
     * Permissive: any allow wins. Restrictive: every row must allow.
     * Scoped resources (e.g. project.get) treat 1 (all) and 2 (members) as allow;
     * unknown non-zero values do not allow.
     *
     * @param  string $resourceName
     * @return bool
     */
    protected function isResourceAllowed($resourceName)
    {
        if (!Permission::hasResource($resourceName)) {
            return self::$resolutionMode === self::RESOLUTION_PERMISSIVE;
        }

        $isScoped = $this->isScopedResource($resourceName);

        foreach (Permission::getPermissionsForResource($resourceName) as $permission) {
            if ($isScoped) {
                $scope = $this->normalizeScopeValue($permission['allowed'] ?? null);
                $allowed = ($scope === self::SCOPE_ALL || $scope === self::SCOPE_MEMBERS);
            } else {
                $allowed = $this->normalizeFlag($permission['allowed'] ?? null) === 1;
            }

            if (self::$resolutionMode === self::RESOLUTION_PERMISSIVE && $allowed) {
                return true;
            }

            if (self::$resolutionMode === self::RESOLUTION_RESTRICTIVE && !$allowed) {
                return false;
            }
        }

        return self::$resolutionMode === self::RESOLUTION_RESTRICTIVE;
    }

    /**
     * Whether a resource uses record-scope values (0/1/2) instead of binary 0/1.
     *
     * @param  string $resourceName
     * @return bool
     */
    public function isScopedResource($resourceName)
    {
        global $settings;

        $scoped = ['project.get'];
        if (isset($settings['system']['acl']['scopedResources'])) {
            $configured = $settings['system']['acl']['scopedResources'];
            if (is_object($configured) && method_exists($configured, 'toArray')) {
                $configured = $configured->toArray();
            }
            if (is_array($configured) && !empty($configured)) {
                $scoped = array_values($configured);
            }
        }

        return in_array($resourceName, $scoped, true);
    }

    /**
     * Resolve the effective record scope for a scoped resource.
     *
     * Privilege rank (not numeric magnitude): all (1) > members (2) > none (0).
     *
     * @param  string $resourceName
     * @return int One of SCOPE_NONE, SCOPE_ALL, SCOPE_MEMBERS
     */
    public function getEffectiveScope($resourceName)
    {
        if (!$this->isScopedResource($resourceName)) {
            return $this->isResourceAllowed($resourceName)
                ? self::SCOPE_ALL
                : self::SCOPE_NONE;
        }

        if (!Permission::hasResource($resourceName)) {
            return self::$resolutionMode === self::RESOLUTION_PERMISSIVE
                ? self::SCOPE_ALL
                : self::SCOPE_NONE;
        }

        $ranks = [
            self::SCOPE_NONE => 0,
            self::SCOPE_MEMBERS => 1,
            self::SCOPE_ALL => 2,
        ];

        if (self::$resolutionMode === self::RESOLUTION_PERMISSIVE) {
            $best = self::SCOPE_NONE;
            foreach (Permission::getPermissionsForResource($resourceName) as $permission) {
                $scope = $this->normalizeScopeValue($permission['allowed'] ?? null);
                if ($ranks[$scope] > $ranks[$best]) {
                    $best = $scope;
                }
            }
            return $best;
        }

        $worst = self::SCOPE_ALL;
        $sawRow = false;
        foreach (Permission::getPermissionsForResource($resourceName) as $permission) {
            $sawRow = true;
            $scope = $this->normalizeScopeValue($permission['allowed'] ?? null);
            if ($ranks[$scope] < $ranks[$worst]) {
                $worst = $scope;
            }
        }

        return $sawRow ? $worst : self::SCOPE_NONE;
    }

    /**
     * Normalize a stored allowed value to a scope constant for scoped resources.
     *
     * Only 0, 1, and 2 are recognized; other non-zero values become none.
     *
     * @param  mixed $flagValue
     * @return int
     */
    public function normalizeScopeValue($flagValue)
    {
        if ($flagValue === null || $flagValue === '') {
            return self::SCOPE_NONE;
        }

        $value = (int) $flagValue;
        if (
            $value === self::SCOPE_NONE
            || $value === self::SCOPE_ALL
            || $value === self::SCOPE_MEMBERS
        ) {
            return $value;
        }

        return self::SCOPE_NONE;
    }

    /**
     * Project ids the current user may access under members scope.
     *
     * @return array
     */
    public function getAccessibleProjectIds()
    {
        if ($this->accessibleProjectIds !== null) {
            return $this->accessibleProjectIds;
        }

        $this->accessibleProjectIds = Project::accessibleIdsForUser(
            $this->userId === null ? '' : $this->userId
        );
        return $this->accessibleProjectIds;
    }

    /**
     * Inject membership record-scope into list/get query params when needed.
     *
     * Sets `$params['aclWhere']` (raw PHQL) consumed by Query. Under members
     * scope, models declaring `acl.systemRecords` also return their system rows.
     *
     * @param  string $modelName
     * @param  array  $params
     * @return void
     */
    public function applyRecordScope($modelName, array &$params)
    {
        $this->applyProjectScope($modelName, $params);
        $this->applyGroupMembershipScope($modelName, $params);
    }

    /**
     * Membership (project.get) part of the record scope.
     *
     * @param  string $modelName
     * @param  array  $params
     * @return void
     */
    protected function applyProjectScope($modelName, array &$params)
    {
        $binding = $this->resolveRecordScopeBinding($modelName);
        if ($binding === null) {
            return;
        }

        if ($binding['scope'] === self::SCOPE_ALL) {
            return;
        }

        if ($binding['scope'] === self::SCOPE_NONE) {
            $params['aclWhere'] = '1 = 0';
            return;
        }

        $aclWhere = Project::buildAclWhere(
            $modelName,
            $binding['binding'],
            $this->getAccessibleProjectIds()
        );

        // System records (e.g. default issue types, projectId NULL) belong to no
        // project, so membership must not hide them; writes need setting.update.
        $metadata = $this->di->get('metaManager')->getModelMeta($modelName);
        if (!empty($metadata['acl']['systemRecords']['field'])) {
            $field = (string) $metadata['acl']['systemRecords']['field'];
            $aclWhere = "({$aclWhere} OR {$modelName}.{$field} = 1)";
        }

        $params['aclWhere'] = $aclWhere;
        $this->applyProjectScopeToRelated($modelName, $params);
    }

    /**
     * Rows of a requested relationship whose model's project binding has
     * `alsoFields` (RBAC D-087) span more than one project, so the parent
     * row being visible does not make them visible: they are limited to
     * rows whose every bound project is in scope.
     *
     * @param  string $modelName
     * @param  array  $params
     * @return void
     */
    protected function applyProjectScopeToRelated($modelName, array &$params)
    {
        foreach ($this->requestedRelatedModels($modelName, $params) as $relName => $relatedModel) {
            $binding = $this->resolveRecordScopeBinding($relatedModel);
            if ($binding === null || Project::alsoScopeFields($binding['binding']) === []) {
                continue;
            }
            $relWhere = Project::buildAclWhere($relName, $binding['binding'], $this->getAccessibleProjectIds());
            $params['aclRelWhere'][$relName] = isset($params['aclRelWhere'][$relName])
                ? '(' . $params['aclRelWhere'][$relName] . ') AND ' . $relWhere
                : $relWhere;
        }
    }

    /**
     * Deny when a project id is outside the effective members scope.
     *
     * @param  string|null $projectId
     * @return void
     * @throws \Gaia\Exception\Access
     */
    public function assertProjectIdInScope($projectId)
    {
        $scope = $this->getEffectiveScope('project.get');
        if ($scope === self::SCOPE_ALL) {
            return;
        }
        if ($scope === self::SCOPE_NONE) {
            $this->denyAccess('Access denied: project scope is none');
        }

        $projectId = (string) $projectId;
        if ($projectId === '' || !in_array($projectId, $this->getAccessibleProjectIds(), true)) {
            $this->denyAccess('Access denied to project outside membership scope');
        }
    }

    /**
     * Deny when a record (by id) is outside membership scope.
     *
     * @param  string $modelName
     * @param  string $recordId
     * @return void
     * @throws \Gaia\Exception\Access
     */
    public function assertRecordIdInScope($modelName, $recordId)
    {
        $this->assertRecordIdInProjectScope($modelName, $recordId);
        $this->assertRecordIdVisibleToMember($modelName, $recordId);
    }

    /**
     * Membership (project.get) part of {@see assertRecordIdInScope()}.
     *
     * @param  string $modelName
     * @param  string $recordId
     * @return void
     * @throws \Gaia\Exception\Access
     */
    protected function assertRecordIdInProjectScope($modelName, $recordId)
    {
        $binding = $this->resolveRecordScopeBinding($modelName);
        if ($binding === null || $binding['scope'] === self::SCOPE_ALL) {
            return;
        }
        if ($binding['scope'] === self::SCOPE_NONE) {
            $this->denyAccess('Access denied: project scope is none');
        }

        $projectId = Project::resolveProjectIdForRecord(
            $modelName,
            $recordId,
            $binding['binding']
        );
        if ($projectId === null || $projectId === '') {
            // Missing record: leave not-found handling to the normal get path.
            return;
        }
        $this->assertProjectIdInScope($projectId);
        foreach (Project::resolveAlsoProjectIdsForRecord($modelName, $recordId, $binding['binding']) as $alsoId) {
            $this->assertProjectIdInScope($alsoId);
        }
    }

    /**
     * Members-only group part of the record scope (D-083): rows of a
     * members-only group (chat rooms) and the rows under them are limited to
     * the group's members, whatever the project scope, admins included. It
     * also limits the rows of each requested relationship
     * (`$params['aclRelWhere']`, keyed by relationship name).
     *
     * @param  string $modelName
     * @param  array  $params
     * @return void
     */
    protected function applyGroupMembershipScope($modelName, array &$params)
    {
        $scope = $this->getGroupMembershipScope();
        $applied = false;

        $where = $scope->visibleWhere($modelName, $modelName);
        if ($where !== null && (!isset($params['aclWhere']) || $params['aclWhere'] !== '1 = 0')) {
            $params['aclWhere'] = empty($params['aclWhere'])
                ? $where
                : '(' . $params['aclWhere'] . ') AND ' . $where;
            $applied = true;
        }

        foreach ($this->requestedRelatedModels($modelName, $params) as $relName => $relatedModel) {
            $relWhere = $scope->visibleWhere($relatedModel, $relName);
            if ($relWhere !== null) {
                $params['aclRelWhere'][$relName] = $relWhere;
                $applied = true;
            }
        }

        if ($applied) {
            $bind = isset($params['aclBind']) && is_array($params['aclBind']) ? $params['aclBind'] : [];
            $params['aclBind'] = array_merge($bind, $scope->bind($this->userId));
        }
    }

    /**
     * The model of each relationship a read joins (`rels`, or `related` for a
     * related read), keyed by relationship name. Many-to-many relationships
     * join their target through a junction and are not listed.
     *
     * @param  string $modelName
     * @param  array  $params
     * @return array
     */
    protected function requestedRelatedModels($modelName, array $params)
    {
        $rels = isset($params['rels']) && is_array($params['rels']) ? $params['rels'] : [];
        if (!empty($params['related'])) {
            $rels[] = (string) $params['related'];
        }
        if (empty($rels)) {
            return [];
        }

        $metadata = $this->di->get('metaManager')->getModelMeta($modelName);
        $relationships = isset($metadata['relationships']) && is_array($metadata['relationships'])
            ? $metadata['relationships']
            : [];

        $models = [];
        foreach ($relationships as $type => $byName) {
            if ($type === 'hasManyToMany' || !is_array($byName)) {
                continue;
            }
            foreach ($byName as $relName => $relMeta) {
                if (in_array($relName, $rels, true) && !empty($relMeta['relatedModel'])) {
                    $models[$relName] = Util::extractClassFromNamespace($relMeta['relatedModel']);
                }
            }
        }
        return $models;
    }

    /**
     * 404 when the record is one the current user may not see under the
     * members-only group rule (D-083), so a hidden room is indistinguishable from a
     * missing one. A missing record is left to the normal not-found handling.
     *
     * @param  string $modelName
     * @param  string $recordId
     * @return void
     * @throws \Gaia\Exception\ResourceNotFound
     */
    protected function assertRecordIdVisibleToMember($modelName, $recordId)
    {
        $scope = $this->getGroupMembershipScope();
        $visible = $scope->visibleWhere($modelName, $modelName);
        if ($visible === null) {
            return;
        }

        $row = $this->di->get('modelsManager')->createBuilder()
            ->columns(['COUNT(*) AS hidden'])
            ->from([$modelName => '\\Gaia\\MVC\\Models\\' . $modelName])
            ->where("{$modelName}.id = :aclRecordId: AND NOT {$visible}")
            ->getQuery()
            ->execute(array_merge(['aclRecordId' => (string) $recordId], $scope->bind($this->userId)))
            ->getFirst();

        if ($row && (int) $row->hidden > 0) {
            throw new \Gaia\Exception\ResourceNotFound(ucfirst($modelName) . ' not found');
        }
    }

    /**
     * A write onto a members-only group (a comment, vote, tag or participant of a
     * chat room) needs the user to be a member of the room it lands in; a room
     * the user can't see answers 404, as for a read (D-083, D-084). A parent
     * that does not exist is left to the model's validation.
     *
     * @param  string $modelName
     * @param  array  $attributes The payload, merged over the stored row for an update
     * @return void
     * @throws \Gaia\Exception\ResourceNotFound
     */
    protected function assertWriteTargetsVisibleToMember($modelName, array $attributes)
    {
        $targets = $this->getGroupMembershipScope()->writeTargets($modelName, $attributes);
        foreach ($targets as $target) {
            $this->assertRecordIdVisibleToMember($target['model'], $target['id']);
        }
    }

    /**
     * Deny removing a row the user may not remove: a model that declares
     * `'acl' => ['removeOwnOnly' => field]` (a chat room's participants) lets a
     * member delete only the row whose field is their own id, so a participant
     * can leave a group but not remove someone else (D-084).
     *
     * @param  string $modelName
     * @param  string $recordId
     * @return void
     * @throws \Gaia\Exception\Access
     */
    public function assertDeleteAllowed($modelName, $recordId)
    {
        $metadata = $this->di->get('metaManager')->getModelMeta($modelName);
        if (empty($metadata['acl']['removeOwnOnly'])) {
            return;
        }

        $stored = $this->loadStoredAttributes($modelName, $recordId);
        $field = (string) $metadata['acl']['removeOwnOnly'];
        if (!empty($stored) && (string) ($stored[$field] ?? '') !== (string) $this->userId) {
            $this->denyAccess("Access denied: {$modelName} rows can only be removed by their own user");
        }
    }

    /**
     * @return GroupMembershipScope
     */
    protected function getGroupMembershipScope()
    {
        $metaManager = $this->di->get('metaManager');
        return new GroupMembershipScope(
            function ($modelName) use ($metaManager) {
                return $metaManager->getModelMeta($modelName);
            },
            function ($groupModel) {
                // Members-only: a stored All reads as Members (D-083).
                return $this->getEffectiveScope($this->buildResourceName($groupModel, 'get')) !== self::SCOPE_NONE;
            }
        );
    }

    /**
     * Deny a create whose attributes fall outside the caller's scope. For a
     * user this is the membership project scope of a new record.
     *
     * @param  string $modelName
     * @param  array  $attributes
     * @return void
     * @throws \Gaia\Exception\Access
     */
    public function assertCreateInScope($modelName, array $attributes)
    {
        $this->assertWriteInScope($modelName, $attributes, null);
    }

    /**
     * The attributes of a new row, with whatever the caller's identity records
     * on it. A user's rows are stamped by the model behaviours, so nothing is
     * added here (see `ServiceAcl::stampCreate()`).
     *
     * @param  string $modelName
     * @param  array  $attributes
     * @return array
     */
    public function stampCreate($modelName, array $attributes)
    {
        return $attributes;
    }

    /**
     * Deny when write attributes target a project outside membership scope.
     *
     * @param  string $modelName
     * @param  array  $attributes
     * @param  string|null $existingId Record id for updates
     * @return void
     * @throws \Gaia\Exception\Access
     */
    public function assertWriteInScope($modelName, array $attributes, $existingId = null)
    {
        // A hidden record (D-083) is not found, whatever the project scope.
        if ($existingId) {
            $this->assertRecordIdVisibleToMember($modelName, $existingId);
        }
        $this->assertWriteTargetsVisibleToMember(
            $modelName,
            $existingId ? $this->mergeOverStoredRecord($modelName, $attributes, $existingId) : $attributes
        );

        $binding = $this->resolveRecordScopeBinding($modelName);
        if ($binding === null || $binding['scope'] === self::SCOPE_ALL) {
            return;
        }
        if ($binding['scope'] === self::SCOPE_NONE) {
            $this->denyAccess('Access denied: project scope is none');
        }

        if ($existingId) {
            $this->assertRecordIdInScope($modelName, $existingId);
        }

        // Path-bound models (e.g. Ideamessage -> Idea): the parent named in the
        // payload must belong to a project in scope. A partial update is read
        // over the stored record, so sending relatedId alone still resolves
        // the new parent through the stored relatedTo.
        $pathAttributes = ($existingId && !empty($binding['binding']['paths']))
            ? $this->mergeOverStoredRecord($modelName, $attributes, $existingId)
            : $attributes;
        $pathProjectId = Project::resolveProjectIdForAttributes($binding['binding'], $pathAttributes);
        if ($pathProjectId !== false) {
            $this->assertProjectIdInScope($pathProjectId);
        }

        // Only references the payload sets are checked; a stored reference was
        // checked when it was written.
        $this->assertReferencesInScope($modelName, $attributes);

        $field = isset($binding['binding']['field']) ? $binding['binding']['field'] : null;
        if ($field && array_key_exists($field, $attributes)) {
            if ($field === 'id' && $modelName === 'Project') {
                $this->assertProjectIdInScope($attributes[$field]);
            } elseif ($field === 'projectId') {
                $this->assertProjectIdInScope($attributes[$field]);
            }
        } elseif (
            $modelName === 'Project'
            && $existingId === null
            && $binding['scope'] === self::SCOPE_MEMBERS
        ) {
            // Creating a project under members scope is allowed when project.create
            // is granted; onboarding adds membership after create.
            return;
        } elseif (
            $existingId === null
            && $field === 'projectId'
            && !array_key_exists('projectId', $attributes)
        ) {
            // create without projectId — model validation handles required fields
            return;
        }
    }

    /**
     * Deny when a reference field in the payload points at a record in a
     * project outside membership scope. References are declared per model as
     * `'acl' => ['references' => [field => ['relatedModel', 'relatedKey', 'projectField']]]`;
     * a missing record is left to the model's validation.
     *
     * @param  string $modelName
     * @param  array  $attributes
     * @return void
     * @throws \Gaia\Exception\Access
     */
    public function assertReferencesInScope($modelName, array $attributes)
    {
        $metadata = $this->di->get('metaManager')->getModelMeta($modelName);
        if (empty($metadata['acl']['references']) || !is_array($metadata['acl']['references'])) {
            return;
        }

        foreach ($metadata['acl']['references'] as $field => $reference) {
            if (!isset($attributes[$field]) || (string) $attributes[$field] === '' || !is_array($reference)) {
                continue;
            }
            $projectId = $this->resolveReferenceProjectId($reference, $attributes[$field]);
            if ($projectId !== null && $projectId !== '') {
                $this->assertProjectIdInScope($projectId);
            }
        }
    }

    /**
     * Project id of the record a reference field points at.
     *
     * @param  array $reference
     * @param  mixed $value
     * @return string|null
     */
    protected function resolveReferenceProjectId(array $reference, $value)
    {
        return Project::resolveProjectIdForReference($reference, $value);
    }

    /**
     * The stored record's attributes with the payload laid over them, so a
     * partial update is checked against the values it will end up with.
     *
     * @param  string $modelName
     * @param  array  $attributes
     * @param  string $existingId
     * @return array
     */
    public function mergeOverStoredRecord($modelName, array $attributes, $existingId)
    {
        return array_merge($this->loadStoredAttributes($modelName, $existingId), $attributes);
    }

    /**
     * Attributes of a stored record, or an empty array when it is missing.
     *
     * @param  string $modelName
     * @param  string $recordId
     * @return array
     */
    protected function loadStoredAttributes($modelName, $recordId)
    {
        $modelClass = '\\Gaia\\MVC\\Models\\' . $modelName;
        if (!class_exists($modelClass)) {
            return [];
        }
        $record = $modelClass::findFirst([
            'conditions' => 'id = :id:',
            'bind' => ['id' => (string) $recordId],
        ]);

        return $record ? $record->toArray() : [];
    }

    /**
     * Deny writes to system records unless the user holds the resource that
     * guards them (e.g. setting.update for system issue statuses and types).
     *
     * Declared per model in metadata as
     * `'acl' => ['systemRecords' => ['field' => 'system', 'resource' => 'setting.update']]`.
     * A write touches a system record when the existing record has the flag
     * set (update, delete, or clearing the flag) or the payload sets it.
     *
     * @param  string $modelName
     * @param  array  $attributes Write payload (empty for deletes)
     * @param  string|null $existingId Record id for updates and deletes
     * @return void
     * @throws \Gaia\Exception\Access
     */
    public function assertSystemRecordWrite($modelName, array $attributes, $existingId = null)
    {
        $metadata = $this->di->get('metaManager')->getModelMeta($modelName);
        if (empty($metadata['acl']['systemRecords']['field']) || empty($metadata['acl']['systemRecords']['resource'])) {
            return;
        }

        $field = (string) $metadata['acl']['systemRecords']['field'];
        $resource = (string) $metadata['acl']['systemRecords']['resource'];

        // Fail closed on the payload: anything that isn't clearly false
        // (e.g. true, "1", "true") counts as setting the flag.
        $isSystem = array_key_exists($field, $attributes)
            && !in_array($attributes[$field], [null, '', 0, '0', false, 'false'], true);

        if (!$isSystem && $existingId) {
            $modelClass = '\\Gaia\\MVC\\Models\\' . $modelName;
            $record = $modelClass::findFirst([
                'conditions' => 'id = :id:',
                'bind' => ['id' => (string) $existingId],
            ]);
            $isSystem = $record && $this->normalizeFlag($record->{$field}) === 1;
        }

        if ($isSystem) {
            $this->checkAccess($resource);
        }
    }

    /**
     * Resolve whether/how project.get record scope applies to a model.
     *
     * Policy (effective scope) stays here; Project groupKeys / membership
     * mapping comes from {@see Project}.
     *
     * @param  string $modelName
     * @return array|null
     */
    protected function resolveRecordScopeBinding($modelName)
    {
        $metadata = $this->di->get('metaManager')->getModelMeta($modelName);
        $aclMeta = isset($metadata['acl']) && is_array($metadata['acl'])
            ? $metadata['acl']
            : [];

        $groups = isset($aclMeta['groups']) && is_array($aclMeta['groups'])
            ? $aclMeta['groups']
            : [];

        // Project-grouped models (including nested groups like Conversationroom)
        // inherit project.get record scope via groupKeys.
        if (in_array('Project', $groups, true)) {
            $groupKey = isset($aclMeta['groupKeys']['Project'])
                ? $aclMeta['groupKeys']['Project']
                : 'projectId';

            return [
                'resource' => 'project.get',
                'scope' => $this->getEffectiveScope('project.get'),
                'binding' => Project::normalizeGroupKeyBinding($groupKey),
            ];
        }

        if (!empty($aclMeta['group'])) {
            // A group's own get: a group cannot carry a permission map (D-075)
            $resource = isset($aclMeta['recordScopeResource'])
                ? (string) $aclMeta['recordScopeResource']
                : $this->buildResourceName($modelName, 'get');
            if (!$this->isScopedResource($resource)) {
                return null;
            }
            return [
                'resource' => $resource,
                'scope' => $this->getEffectiveScope($resource),
                'binding' => Project::selfBinding(),
            ];
        }

        return null;
    }

    /**
     * Normalize a stored `allowed` flag to binary allow (1) or deny (0).
     *
     * @param  mixed $flagValue
     * @return int
     */
    protected function normalizeFlag($flagValue)
    {
        if ($flagValue === null || $flagValue === '') {
            return 0;
        }

        return ((int) $flagValue > 0) ? 1 : 0;
    }

    /**
     * Apply ACL on model/related model fields using `{module}.{field}.get`.
     * Only fields the user can access are kept for the API response allow-list.
     *
     * @param  array  $values
     * @param  string $modelAlias
     * @param  array  $params
     * @return void
     */
    public function applyACLOnFields($values, $modelAlias, $params)
    {
        $fields = [];

        foreach ($values as $fieldName => $value) {
            if (!is_array($value)) {
                $this->applyACLByScalarField($fieldName, $modelAlias, $params, $fields);
            } else {
                $this->applyACLByObjectField($fieldName, $modelAlias, $value, $fields);
            }
        }

        $this->allowedFields = $fields;
    }

    /**
     * Apply ACL on a scalar field using action-based field identity.
     *
     * @param  string $fieldName
     * @param  string $modelAlias
     * @param  array  $params
     * @param  array  $fields
     * @return void
     */
    protected function applyACLByScalarField($fieldName, $modelAlias, $params, &$fields)
    {
        $targetModel = $modelAlias;
        $targetField = $fieldName;
        $allowedField = $fieldName;
        $aliasByFields = $this->getAliasByFields($params);

        if (in_array($fieldName, array_keys($aliasByFields))) {
            $column = $aliasByFields[$fieldName];
            // A bare name (`subject AS s`) is a field of the base model.
            list($moduleName, $moduleField) = strpos($column, '.') === false
                ? [$modelAlias, $column]
                : explode('.', $column, 2);
            $isModel = $modelAlias === $moduleName;

            if (!$isModel) {
                $relName = $moduleName;
                $moduleName = $this->getRelatedModelName($modelAlias, $relName);
            }
            $targetModel = $moduleName;
            $targetField = $moduleField;
            $allowedField = $fieldName;
        }

        if ($this->isFieldActionAllowed($targetModel, $targetField, 'get')) {
            $fields[$allowedField] = $allowedField;
        }
    }

    /**
     * Apply ACL on an object (related) field set.
     *
     * @param  string $fieldName
     * @param  string $modelAlias
     * @param  array  $values
     * @param  array  $fields
     * @return void
     */
    protected function applyACLByObjectField($fieldName, $modelAlias, $values, &$fields)
    {
        $isModel = $modelAlias === $fieldName;
        $relatedModelName = $isModel ? $modelAlias : $this->getRelatedModelName($modelAlias, $fieldName);

        foreach (array_keys($values) as $nestedField) {
            $allowedField = "{$fieldName}.{$nestedField}";
            if ($this->isFieldActionAllowed($relatedModelName, $nestedField, 'get')) {
                $fields[] = $allowedField;
            }
        }
    }

    /**
     * Get the alias by fields.
     *
     * @param  array $params
     * @return array
     */
    protected function getAliasByFields($params)
    {
        $aliasByFields = [];
        if (empty($params['fields'])) {
            return $aliasByFields;
        }

        foreach ($params['fields'] as $requestedField) {
            // Only a `field AS alias` expression; a plain field whose name merely contains "as" has no alias
            if (preg_match('/^(\S+)\s+AS\s+(\S+)$/i', trim($requestedField), $matches)) {
                $aliasByFields[$matches[2]] = $matches[1];
            }
        }

        return $aliasByFields;
    }

    /**
     * Get the allowed fields.
     *
     * @return array
     */
    public function getAllowedFields()
    {
        return $this->allowedFields;
    }

    /**
     * Build `{module}.{field}.{action}` resource name.
     *
     * @param  string $modelName
     * @param  string $field
     * @param  string $action
     * @return string
     */
    protected function buildFieldResourceName($modelName, $field, $action)
    {
        return strtolower($modelName) . '.' . $field . '.' . $action;
    }

    /**
     * Resolve a column alias (base model or relationship name) to a model name.
     *
     * @param  string $modelAlias
     * @param  string $columnAlias
     * @return string|null
     */
    protected function resolveColumnModel($modelAlias, $columnAlias)
    {
        if ($columnAlias === $modelAlias) {
            return $modelAlias;
        }

        $relMeta = $this->di->get('metaManager')->getRelationshipMeta(
            $modelAlias,
            $columnAlias,
            false
        );

        if (empty($relMeta)) {
            return null;
        }

        return $this->getRelatedModelName($modelAlias, $columnAlias);
    }

    /**
     * Whether a field always bypasses field ACL (id / linkage FKs).
     *
     * Shared rules with AclMapCatalog so catalog exclusions and runtime
     * bypass stay aligned (D-035).
     *
     * @param  string $modelName
     * @param  string $field
     * @return bool
     */
    protected function isStructuralField($modelName, $field)
    {
        if ($field === 'id' || AclMapCatalog::isLinkageIdFieldName($field)) {
            return true;
        }

        try {
            $meta = $this->di->get('metaManager')->getModelMeta($modelName);
        } catch (\Throwable $e) {
            return false;
        }

        return AclMapCatalog::isStructuralFieldName($field, $meta);
    }

    /**
     * Whether a model declares a computed field of this name (metadata key `computed`, Workspaces D-013). Unreadable
     * metadata reads as no computed field, so the ordinary field rules apply.
     *
     * @param  string $modelName
     * @param  string $field
     * @return bool
     */
    protected function isComputedField($modelName, $field)
    {
        try {
            return $this->di->get('metaManager')->isComputedField($modelName, $field);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether a field is flagged `system` in the model metadata: hidden from the API, never user-written (D-071).
     * The action lets `ServiceAcl` open a system field to the service a resource names (D-072); users never get one.
     *
     * @param  string $modelName
     * @param  string $field
     * @param  string $action get|create|update
     * @return bool
     */
    protected function isSystemField($modelName, $field, $action = 'get')
    {
        // A deny rule fails closed: if the metadata cannot be read, treat the field as hidden.
        try {
            return $this->di->get('metaManager')->isSystemField($modelName, $field);
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Get the related model name.
     *
     * @param  string $modelAlias
     * @param  string $relName
     * @return string
     */
    protected function getRelatedModelName($modelAlias, $relName)
    {
        return $this->di->get('metaManager')->getRelatedModelName($modelAlias, $relName);
    }
}
