<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Meta;

/**
 * A resource's permission map: the `acl.permissions` key of its metadata, which lets a resource that is only a part
 * of another one borrow that resource's permissions (D-075).
 *
 *     'acl' => [
 *         'permissions' => [
 *             'get' => 'doc.get',               // list, detail and related reads need doc.get
 *             'create' => 'doccontent.update',  // creating needs doccontent.update
 *         ],
 *     ],
 *
 * Each key is an ACL action (`get` covers list, detail and related reads, as every REST read is the get action);
 * each value is the `{resource}.{action}` permission that authorizes it in place of `{resource}.{action}` of the
 * model itself. Unmapped actions keep their own permission. The named permission is checked as it is: a map on
 * the named resource is not followed.
 *
 * apply() validates the map when the metadata is loaded, so a map naming an unknown action or resource fails fast.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Meta
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class PermissionMap
{
    /**
     * The key under the metadata's `acl` block that holds the map.
     *
     * @var string
     */
    public const KEY = 'permissions';

    /**
     * The ACL actions a map may name, as keys and in the permissions it maps to.
     *
     * @var string[]
     */
    public const ACTIONS = ['get', 'create', 'update', 'delete'];

    /**
     * This function validates a model's permission map and returns the metadata with the map normalized (permission
     * names lower case). Metadata without a map is returned unchanged.
     *
     * @param string $model Model name, for the error messages
     * @param array $metadata The model's metadata, as in app/metadata/model/{Model}.php
     * @return array
     * @throws \Gaia\Exception\Exception When the map is invalid
     */
    public static function apply($model, array $metadata)
    {
        if (!isset($metadata['acl']) || !is_array($metadata['acl']) || !array_key_exists(self::KEY, $metadata['acl'])) {
            return $metadata;
        }

        $map = $metadata['acl'][self::KEY];
        if (!is_array($map) || $map === array()) {
            self::fail($model, 'must be a non-empty array of action => permission');
        }
        // A group's record scope and the group prerequisite of its members check the group's own get (D-028), so
        // a map on a group would split its access in two (D-075)
        if (!empty($metadata['acl']['group'])) {
            self::fail($model, 'is not allowed on an authorization group (acl.group)');
        }

        $normalized = array();
        foreach ($map as $action => $permission) {
            if (!in_array($action, self::ACTIONS, true)) {
                self::fail($model, "maps unknown action '{$action}' (one of " . implode(', ', self::ACTIONS) . ')');
            }
            $normalized[$action] = self::normalizePermission($model, $action, $permission);
        }

        $metadata['acl'][self::KEY] = $normalized;

        return $metadata;
    }

    /**
     * This function returns the permission that authorizes an action on a model, from its (validated) metadata:
     * the mapped permission, or null when the action is not mapped.
     *
     * @param array $modelMeta The model's loaded metadata
     * @param string $action
     * @return string|null e.g. doc.get
     */
    public static function resolve(array $modelMeta, $action)
    {
        $action = strtolower((string) $action);
        if (empty($modelMeta['acl'][self::KEY][$action])) {
            return null;
        }

        return (string) $modelMeta['acl'][self::KEY][$action];
    }

    /**
     * This function validates one mapped permission and returns it lower case.
     *
     * @param string $model
     * @param string $action
     * @param mixed $permission
     * @return string
     * @throws \Gaia\Exception\Exception
     */
    private static function normalizePermission($model, $action, $permission)
    {
        $parts = is_string($permission) ? explode('.', strtolower(trim($permission))) : array();
        if (count($parts) !== 2 || $parts[0] === '' || !in_array($parts[1], self::ACTIONS, true)) {
            self::fail($model, "maps '{$action}' to '" . (is_string($permission) ? $permission : gettype($permission))
                . "', which is not a {resource}.{action} permission");
        }
        if (!self::isKnownResource($parts[0])) {
            self::fail($model, "maps '{$action}' to '{$permission}', whose resource '{$parts[0]}' is unknown");
        }

        return $parts[0] . '.' . $parts[1];
    }

    /**
     * Whether a resource name (lower case) names a model with a metadata file.
     *
     * @param string $resource
     * @return bool
     */
    private static function isKnownResource($resource)
    {
        return preg_match('/^[a-z][a-z0-9]*\z/', $resource) === 1
            && is_file(APP_PATH . Manager::basePath . '/model/' . ucfirst($resource) . '.php');
    }

    /**
     * @param string $model
     * @param string $problem
     * @return void
     * @throws \Gaia\Exception\Exception
     */
    private static function fail($model, $problem)
    {
        throw new \Gaia\Exception\Exception("Permission map of model {$model} {$problem}.");
    }
}
