<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Core\MVC\Models\Relationships;

use Gaia\Core\MVC\Models\Relationship;

/**
 * This class is base for hasOne, HasMany and belongsTo relationships.
 *
 * @author   Rana Nouman <ranamnouman@gmail.com>
 * @package  Foundation\Core\MVC\Models\Relationships
 * @category HasOneAndManyBase
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class HasOneAndManyBase extends Relationship
{
    /**
     * This function prepares join based on relationship meta and set that join in query builder.
     *
     * @param string                           $relationshipName
     * @param array                            $relationshipMeta
     * @param string                           $modelAlias
     * @param string                           $joinType
     * @param \Phalcon\Mvc\Model\Query\Builder $queryBuilder
     */
    public function prepareJoin($relationshipName, $relationshipMeta, $modelAlias, $joinType, $queryBuilder, $relConditions = null, $relConditionKey = null)
    {
        $relatedModel = $relationshipMeta['relatedModel'];

        // If an exclusive condition is defined then use that
        if (isset($relationshipMeta['conditionExclusive'])) {
            $relatedQuery = $relationshipMeta['conditionExclusive'];
        } else {
            $relatedQuery = $modelAlias . '.' . $relationshipMeta['primaryKey'] .
                ' = ' . $relationshipName . '.' . $relationshipMeta['relatedKey'];
        }

        // if a condition is set in the metadata then use it; the related-records path passes a key to
        // rename the alias in it, a ?rels= join uses it as written
        if (isset($relationshipMeta['condition'])) {
            $condition = isset($relConditionKey)
                ? str_replace($relConditionKey['keyToReplace'], $relConditionKey['key'], $relationshipMeta['condition'])
                : $relationshipMeta['condition'];
            $relatedQuery .= ' AND ' . $condition;
        }

        if (isset($relConditions)) {
            $relatedQuery .= " AND $relConditions[0]";
        }
        // for each relationship apply the relationship joins to phalcon query object
        $queryBuilder->join($relatedModel, $relatedQuery, $relationshipName, $joinType);
    }
}