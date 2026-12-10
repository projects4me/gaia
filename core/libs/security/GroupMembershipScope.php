<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Security;

/**
 * The membership part of record scope for members-only groups (RBAC D-083).
 *
 * A group model that declares
 * `'acl' => ['group' => true, 'membership' => ['model', 'groupKey', 'userKey']]`
 * (e.g. Chatroom, whose members are its Conversers) is visible only to its
 * members: its scope is Members or None, never All, so nobody bypasses it,
 * admins included. A row joins such a group through
 * `acl.groupKeys.<Group>`: a field naming the group row (e.g. Converser's
 * `chatRoomId`), or `paths` with a `when` (e.g. a Comment whose relatedTo is
 * `chatrooms`). A path may lead to another model that itself joins the group
 * (a Vote on a Comment in a chat room); paths are followed as deep as they go.
 * Rows on no path of a group are not limited by it.
 *
 * This class only builds the PHQL predicate; {@see Acl} decides when to apply
 * it. Every value is bound: the current user as `:aclGroupUserId:` and each
 * `when` value as `:aclGroupValueN:` (see {@see bind()}). Field and model names
 * come from model metadata only.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Libraries\Security
 * @category Library
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class GroupMembershipScope
{
    /** Bind parameter holding the current user's id. */
    const USER_BIND = 'aclGroupUserId';

    /**
     * @var callable fn(string $modelName): array model metadata
     */
    private $modelMeta;

    /**
     * @var callable fn(string $groupModel): bool, whether the caller's scope
     *               on the group is Members (true) or None (false)
     */
    private $membersScope;

    /**
     * @var int Counter that keeps subquery aliases unique within this scope
     */
    private $aliasCounter = 0;

    /**
     * @var array The `when` values the predicates built so far bind
     */
    private $values = [];

    /**
     * @param callable $modelMeta    fn(string $modelName): array, the model's metadata
     * @param callable $membersScope fn(string $groupModel): bool, Members (true) or None (false)
     */
    public function __construct(callable $modelMeta, callable $membersScope)
    {
        $this->modelMeta = $modelMeta;
        $this->membersScope = $membersScope;
    }

    /**
     * The bind values of every predicate this instance built.
     *
     * @param  string|null $userId
     * @return array
     */
    public function bind($userId)
    {
        return array_merge([self::USER_BIND => (string) $userId], $this->values);
    }

    /**
     * Whether rows of the model can belong to a members-only group, directly
     * or through a parent.
     *
     * @param  string $modelName
     * @return bool
     */
    public function applies($modelName)
    {
        return $this->reaches((string) $modelName, []);
    }

    /**
     * PHQL predicate true for the rows of the model, under the alias, that the
     * bound user may see; null when no members-only group limits the model.
     *
     * @param  string $modelName
     * @param  string $alias
     * @return string|null
     */
    public function visibleWhere($modelName, $alias)
    {
        $modelName = (string) $modelName;
        if (!$this->applies($modelName)) {
            return null;
        }

        return $this->buildVisible($modelName, (string) $alias, []);
    }

    /**
     * The group rows (or rows leading to one) a write of the attributes lands
     * under: for each path of the model whose `when` the attributes match, the
     * parent model and the id the attributes name. A create or update is only
     * allowed when the user can see each of them.
     *
     * @param  string $modelName
     * @param  array  $attributes The write payload, merged over the stored row for an update
     * @return array  List of ['model' => string, 'id' => string]
     */
    public function writeTargets($modelName, array $attributes)
    {
        $modelName = (string) $modelName;
        $targets = [];
        foreach ($this->parentPaths($modelName) as $path) {
            if (!$this->reaches($path['relatedModel'], [$modelName])) {
                continue;
            }
            foreach ($path['when'] as $field => $value) {
                if (!isset($attributes[$field]) || (string) $attributes[$field] !== (string) $value) {
                    continue 2;
                }
            }
            $id = isset($attributes[$path['localKey']]) ? (string) $attributes[$path['localKey']] : '';
            if ($id !== '') {
                $targets[] = ['model' => $path['relatedModel'], 'id' => $id];
            }
        }
        return $targets;
    }

    /**
     * @param  string $modelName
     * @param  array  $visited Models on the current path, to stop at a cycle
     * @return bool
     */
    private function reaches($modelName, array $visited)
    {
        if (in_array($modelName, $visited, true)) {
            return false;
        }
        if ($this->membership($modelName) !== null) {
            return true;
        }

        $visited[] = $modelName;
        foreach ($this->parentPaths($modelName) as $path) {
            if ($this->reaches($path['relatedModel'], $visited)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param  string $modelName
     * @param  string $alias
     * @param  array  $visited
     * @return string
     */
    private function buildVisible($modelName, $alias, array $visited)
    {
        $parts = [];
        $membership = $this->membership($modelName);
        if ($membership !== null) {
            $parts[] = $this->memberPredicate($modelName, $membership, $alias);
        }

        $visited[] = $modelName;
        foreach ($this->parentPaths($modelName) as $path) {
            $parent = $path['relatedModel'];
            if (in_array($parent, $visited, true) || !$this->reaches($parent, $visited)) {
                continue;
            }
            $parts[] = $this->parentPredicate($path, $alias, $visited);
        }

        return empty($parts) ? '1 = 1' : '(' . implode(' AND ', $parts) . ')';
    }

    /**
     * The bound user is a member of the group row; never true under None.
     *
     * @param  string $groupModel
     * @param  array  $membership
     * @param  string $alias
     * @return string
     */
    private function memberPredicate($groupModel, array $membership, $alias)
    {
        if (!call_user_func($this->membersScope, $groupModel)) {
            return '1 = 0';
        }

        $member = $this->nextAlias($membership['model']);
        return "{$alias}.id IN ("
            . "SELECT {$member}.{$membership['groupKey']} FROM [" . $this->fqcn($membership['model']) . "] AS {$member}"
            . " WHERE {$member}.{$membership['userKey']} = :" . self::USER_BIND . ':'
            . " AND {$member}.deleted = 0)";
    }

    /**
     * The row does not point, through the path, at a parent the user can't see.
     *
     * @param  array  $path
     * @param  string $alias
     * @param  array  $visited
     * @return string
     */
    private function parentPredicate(array $path, $alias, array $visited)
    {
        $parentAlias = $this->nextAlias($path['relatedModel']);
        $hidden = 'NOT ' . $this->buildVisible($path['relatedModel'], $parentAlias, $visited);

        $conditions = [];
        foreach ($path['when'] as $field => $value) {
            $conditions[] = "{$alias}.{$field} = :" . $this->bindValue($value) . ':';
        }
        $conditions[] = "{$alias}.{$path['localKey']} IS NOT NULL";
        $conditions[] = "{$alias}.{$path['localKey']} IN ("
            . "SELECT {$parentAlias}.{$path['relatedKey']} FROM [" . $this->fqcn($path['relatedModel']) . "]"
            . " AS {$parentAlias} WHERE {$hidden})";

        return 'NOT (' . implode(' AND ', $conditions) . ')';
    }

    /**
     * The model's membership rule when it is a members-only group, or null.
     *
     * @param  string $modelName
     * @return array|null
     */
    private function membership($modelName)
    {
        $acl = $this->aclMeta($modelName);
        if (empty($acl['group']) || empty($acl['membership']) || !is_array($acl['membership'])) {
            return null;
        }

        $rule = $acl['membership'];
        foreach (['model', 'groupKey', 'userKey'] as $key) {
            if (empty($rule[$key])) {
                return null;
            }
        }

        return [
            'model' => (string) $rule['model'],
            'groupKey' => (string) $rule['groupKey'],
            'userKey' => (string) $rule['userKey'],
        ];
    }

    /**
     * Every path from the model to a row of a members-only group, normalized:
     * ['when' => [...], 'localKey', 'relatedModel', 'relatedKey']. A path's
     * relatedModel defaults to the group itself.
     *
     * @param  string $modelName
     * @return array
     */
    private function parentPaths($modelName)
    {
        $acl = $this->aclMeta($modelName);
        $groupKeys = isset($acl['groupKeys']) && is_array($acl['groupKeys']) ? $acl['groupKeys'] : [];

        $normalized = [];
        foreach ($groupKeys as $group => $key) {
            if ($group === $modelName || $this->membership($group) === null) {
                continue;
            }

            $paths = is_array($key)
                ? ((!empty($key['paths']) && is_array($key['paths'])) ? $key['paths'] : [])
                : [['localKey' => (string) $key]];

            foreach ($paths as $path) {
                if (!is_array($path)) {
                    continue;
                }
                $normalized[] = [
                    'when' => (!empty($path['when']) && is_array($path['when'])) ? $path['when'] : [],
                    'localKey' => isset($path['localKey']) ? (string) $path['localKey'] : 'relatedId',
                    'relatedModel' => !empty($path['relatedModel']) ? (string) $path['relatedModel'] : $group,
                    'relatedKey' => isset($path['relatedKey']) ? (string) $path['relatedKey'] : 'id',
                ];
            }
        }
        return $normalized;
    }

    /**
     * Record a `when` value to bind and return its parameter name.
     *
     * @param  mixed $value
     * @return string
     */
    private function bindValue($value)
    {
        $name = 'aclGroupValue' . count($this->values);
        $this->values[$name] = (string) $value;
        return $name;
    }

    /**
     * @param  string $modelName
     * @return array
     */
    private function aclMeta($modelName)
    {
        $meta = call_user_func($this->modelMeta, $modelName);
        return (is_array($meta) && isset($meta['acl']) && is_array($meta['acl'])) ? $meta['acl'] : [];
    }

    /**
     * @param  string $modelName
     * @return string
     */
    private function nextAlias($modelName)
    {
        $this->aliasCounter++;
        return 'Group' . $modelName . $this->aliasCounter;
    }

    /**
     * PHQL needs the class name in a subquery.
     *
     * @param  string $modelName
     * @return string
     */
    private function fqcn($modelName)
    {
        return 'Gaia\\MVC\\Models\\' . $modelName;
    }
}
