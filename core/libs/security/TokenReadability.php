<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Security;

use Gaia\MVC\Models\Permission;

/**
 * Whether an introspected token may read each resource, and each field, that
 * the calling service indexes (RBAC D-085).
 *
 * Each decision is the one the token's own request would get from Gaia's ACL:
 * `Acl` for a user or an agent (roles under the resolution mode, closed
 * resources, authorization groups, permission maps and field ACL), `ServiceAcl`
 * for a service token (the resource's service opt-in), both narrowed by the
 * token's scope and its hard exclusions (D-064). A field is readable only when
 * its resource is. Record scope (D-060) is not part of it: services read the
 * token's `projectIds` for that.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Security
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TokenReadability
{
    /**
     * @var \Phalcon\Di\FactoryDefault
     */
    private $di;

    /**
     * @param \Phalcon\Di\FactoryDefault|null $di Null uses the default container
     */
    public function __construct($di = null)
    {
        $this->di = $di ?: \Phalcon\Di\Di::getDefault();
    }

    /**
     * Readability for a user's or an agent's token.
     *
     * @param  string      $userId   The token's user (an agent's user for an agent)
     * @param  string|null $scope    The token's OAuth scope
     * @param  array       $readable Resource name => list of field names
     * @return array<string, array{get: bool, fields: array<string, bool>}>
     */
    public function forUser($userId, $scope, array $readable)
    {
        return $this->resolve(new Acl($this->di), (string) $userId, $scope, $readable);
    }

    /**
     * Readability for a service client's own token.
     *
     * @param  string      $kind     The token's service kind
     * @param  string      $clientId The token's client id
     * @param  string|null $scope    The token's OAuth scope
     * @param  array       $readable Resource name => list of field names
     * @return array<string, array{get: bool, fields: array<string, bool>}>
     */
    public function forService($kind, $clientId, $scope, array $readable)
    {
        return $this->resolve(new ServiceAcl($this->di, $kind, null, $clientId), null, $scope, $readable);
    }

    /**
     * @param  Acl         $acl
     * @param  string|null $userId
     * @param  string|null $scope
     * @param  array       $readable
     * @return array
     */
    private function resolve(Acl $acl, $userId, $scope, array $readable)
    {
        // The actor's permissions are not the request's: put the request's back.
        $requestPermissions = Permission::snapshotEffectivePermissions();
        try {
            return $this->judge($acl->loadActor($userId)->setTokenScope(new TokenScope($scope)), $readable);
        } finally {
            Permission::restoreEffectivePermissions($requestPermissions);
        }
    }

    /**
     * @param  Acl   $acl      An ACL loaded for the token's actor and scope
     * @param  array $readable
     * @return array
     */
    private function judge(Acl $acl, array $readable)
    {
        $result = [];
        foreach ($readable as $resource => $fields) {
            $resource = strtolower((string) $resource);
            $modelName = ucfirst($resource);
            $get = $acl->isModelActionAllowed($modelName, 'get');

            $fieldDecisions = [];
            foreach ((array) $fields as $field) {
                $field = (string) $field;
                $fieldDecisions[$field] = $get && $acl->isFieldActionAllowed($modelName, $field, 'get');
            }

            $result[$resource] = ['get' => $get, 'fields' => $fieldDecisions];
        }

        return $result;
    }
}
