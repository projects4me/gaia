<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Security;

/**
 * The participant rule of record scope (RBAC D-083): rows a model marks as
 * participant-only (e.g. direct and group conversation rooms) are visible only
 * to the users listed in its participant model, and so is every row that
 * reaches such a row through its ACL paths. Nobody bypasses it, admins
 * included.
 *
 * A model opts in with
 * `'acl' => ['participants' => ['field', 'values', 'model', 'roomKey', 'userKey']]`.
 * A model under it is found through its `acl.groupKeys.Project.paths`, its
 * `acl.references` and `acl.participantPaths` (paths for models whose project
 * binding does not name the parent, e.g. Vote or a view keyed by the room id),
 * followed as deep as they go.
 *
 * This class only builds the PHQL predicate; {@see Acl} decides when to apply
 * it. The current user is bound as `:aclParticipantUserId:`.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Libraries\Security
 * @category Library
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ParticipantScope
{
    /** Bind parameter holding the current user's id. */
    const USER_BIND = 'aclParticipantUserId';

    /**
     * @var callable fn(string $modelName): array model metadata
     */
    private $modelMeta;

    /**
     * @var int Counter that keeps subquery aliases unique within a predicate
     */
    private $aliasCounter = 0;

    /**
     * @param callable $modelMeta fn(string $modelName): array, the model's metadata
     */
    public function __construct(callable $modelMeta)
    {
        $this->modelMeta = $modelMeta;
    }

    /**
     * The bind values the predicates need.
     *
     * @param  string|null $userId
     * @return array
     */
    public function bind($userId)
    {
        return [self::USER_BIND => (string) $userId];
    }

    /**
     * Whether rows of the model can be participant-only, directly or through
     * a parent.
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
     * bound user may see; null when the rule does not apply to the model.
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

        $this->aliasCounter = 0;
        return $this->buildVisible($modelName, (string) $alias, []);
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
        if ($this->ownRule($modelName) !== null) {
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
        $rule = $this->ownRule($modelName);
        if ($rule !== null) {
            $parts[] = $this->ownPredicate($rule, $alias);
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
     * Not participant-only, or the bound user is a participant.
     *
     * @param  array  $rule
     * @param  string $alias
     * @return string
     */
    private function ownPredicate(array $rule, $alias)
    {
        $participant = $this->nextAlias($rule['model']);
        $values = implode(', ', array_map(function ($value) {
            return "'" . addslashes((string) $value) . "'";
        }, $rule['values']));

        return "({$alias}.{$rule['field']} NOT IN ({$values})"
            . " OR {$alias}.{$rule['relatedKey']} IN ("
            . "SELECT {$participant}.{$rule['roomKey']} FROM [" . $this->fqcn($rule['model']) . "] AS {$participant}"
            . " WHERE {$participant}.{$rule['userKey']} = :" . self::USER_BIND . ':'
            . " AND {$participant}.deleted = 0))";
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
            $conditions[] = "{$alias}.{$field} = '" . addslashes((string) $value) . "'";
        }
        $conditions[] = "{$alias}.{$path['localKey']} IS NOT NULL";
        $conditions[] = "{$alias}.{$path['localKey']} IN ("
            . "SELECT {$parentAlias}.{$path['relatedKey']} FROM [" . $this->fqcn($path['relatedModel']) . "]"
            . " AS {$parentAlias} WHERE {$hidden})";

        return 'NOT (' . implode(' AND ', $conditions) . ')';
    }

    /**
     * The model's own participant rule, normalized, or null.
     *
     * @param  string $modelName
     * @return array|null
     */
    private function ownRule($modelName)
    {
        $acl = $this->aclMeta($modelName);
        if (empty($acl['participants']) || !is_array($acl['participants'])) {
            return null;
        }

        $rule = $acl['participants'];
        foreach (['field', 'values', 'model', 'roomKey', 'userKey'] as $key) {
            if (empty($rule[$key])) {
                return null;
            }
        }

        return [
            'field' => (string) $rule['field'],
            'values' => array_values((array) $rule['values']),
            'model' => (string) $rule['model'],
            'roomKey' => (string) $rule['roomKey'],
            'userKey' => (string) $rule['userKey'],
            'relatedKey' => isset($rule['relatedKey']) ? (string) $rule['relatedKey'] : 'id',
        ];
    }

    /**
     * Every path from the model to a parent row, normalized:
     * ['when' => [...], 'localKey', 'relatedModel', 'relatedKey'].
     *
     * @param  string $modelName
     * @return array
     */
    private function parentPaths($modelName)
    {
        $acl = $this->aclMeta($modelName);
        $paths = [];

        $projectKey = isset($acl['groupKeys']['Project']) ? $acl['groupKeys']['Project'] : null;
        if (is_array($projectKey) && !empty($projectKey['paths']) && is_array($projectKey['paths'])) {
            $paths = array_merge($paths, $projectKey['paths']);
        }

        if (!empty($acl['participantPaths']) && is_array($acl['participantPaths'])) {
            $paths = array_merge($paths, $acl['participantPaths']);
        }

        if (!empty($acl['references']) && is_array($acl['references'])) {
            foreach ($acl['references'] as $field => $reference) {
                if (is_array($reference)) {
                    $paths[] = array_merge($reference, ['localKey' => $field, 'when' => []]);
                }
            }
        }

        $normalized = [];
        foreach ($paths as $path) {
            if (!is_array($path) || empty($path['relatedModel'])) {
                continue;
            }
            $normalized[] = [
                'when' => (!empty($path['when']) && is_array($path['when'])) ? $path['when'] : [],
                'localKey' => isset($path['localKey']) ? (string) $path['localKey'] : 'relatedId',
                'relatedModel' => (string) $path['relatedModel'],
                'relatedKey' => isset($path['relatedKey']) ? (string) $path['relatedKey'] : 'id',
            ];
        }
        return $normalized;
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
        return 'Participant' . $modelName . $this->aliasCounter;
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
