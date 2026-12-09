<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Core\MVC\Models;

use Phalcon\Mvc\Model\MetaData;
use Gaia\Libraries\Meta\Manager;
use Gaia\Libraries\Utils\Util;
use Gaia\Core\MVC\Models\Query\Clause;
use Gaia\Core\MVC\Models\Query\ComputedColumns;
use Gaia\Core\MVC\Models\Query\CountParam;

/**
 * This class prepares phalcon supported queries (PHQL) by the given metadata.
 *
 * Query object e.g $query is created inside model. Model calls $query functions e.g prepareReadQuery to build
 * up required query and then it execute that query to get desired result.
 *
 * ```php
 *
 * $query = new \Gaia\Core\MVC\Models\Query();
 * $query->prepareReadQuery($this->getmodelNamespace(), $params);
 * $phalconQuery = $query->getPhalconQuery() // getPhalconQuery() function will return Query object of Phalcon.
 * $data = $phalconQuery->execute();
 *
 * ```
 *
 * @author   Rana Nouman <ranamnouman@gmail.com>
 * @package  Core\Mvc\Models
 * @category Query
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Query
{
    /**
     * This is the id of model being requested by user.
     *
     * @var string
     */
    public $modelId;

    /**
     * Phalcon query builder.
     *
     * @var \Phalcon\Mvc\Model\Query\Builder
     */
    protected $queryBuilder;

    /**
     * The dependency injector used by this class
     *
     * @var \Phalcon\Di\DiInterface $di
     */
    protected $di;

    /**
     * Alias of model.
     *
     * @var string
     */
    public $modelAlias;

    /**
     * This contains all the clauses related to query.
     */
    protected $clause;

    /**
     * Query constructor.
     *
     * @param \Phalcon\Di\DiInterface $di
     * @param string               $modelAlias Alias of Model.
     * @param string               $id         Model identifier.
     */
    public function __construct(\Phalcon\Di\FactoryDefault $di, $modelAlias, $id)
    {
        $this->di = $di;
        $this->queryBuilder = $this->di->get('modelsManager')->createBuilder();
        $this->clause = $this->getQueryClause();
        $this->modelAlias = $modelAlias;
        $this->modelId = $id;
    }

    public function getQueryClause()
    {
        $clause = new Clause($this->di);
        return $clause;
    }

    /**
     * This function is used to prepare select query for an model. It firsts set the where clause
     * in query builder if a model with an "id" is requested. Then it calls prepareSelectQuery
     * function in order to create a query.
     *
     * @param string                             $modelNamespace namespace of the model.
     * @param array                              $params         Array of requested params.
     * @param \Gaia\Core\MVC\Models\Relationship $relationship
     */
    public function prepareReadQuery($modelNamespace, $params, $relationship)
    {
        $this->clause->updateBaseWhereWithId($modelNamespace, $this->modelId);
        $this->prepareSelectQuery($modelNamespace, $params, $relationship);
    }

    /**
     * This function is used to prepare select query for collection of model.
     *
     * @param string                             $modelNamespace namespace of the model.
     * @param array                              $params         Array of requested params.
     * @param \Gaia\Core\MVC\Models\Relationship $relationship
     */
    public function prepareReadAllQuery($modelNamespace, $params, $relationship)
    {
        $this->prepareSelectQuery($modelNamespace, $params, $relationship);
    }

    /**
     * This function is responsible to prepare select query for the model.
     *
     * @param string                             $modelNamespace namespace of the model.
     * @param array                              $params         Array of requested params.
     * @param \Gaia\Core\MVC\Models\Relationship $relationship
     */
    public function prepareSelectQuery($modelNamespace, $params, $relationship)
    {
        $computed = $this->getComputedColumns();
        $computedNames = $this->takeComputedFields($params, $computed);

        $this->setFieldsForQuery($params, $relationship);
        $this->filterFieldsByAcl($params);
        $this->beforePrepareQuery($params);

        $this->queryBuilder->from([$this->modelAlias => $modelNamespace]);
        // prepare count statement
        if (isset($params['count']) && !empty($params['count'])) {
            $params['fields'][] = CountParam::parse($params['count'])->toColumn();
        }

        // Computed fields are selected as their expressions (Workspaces D-013).
        $selectedComputed = $this->authorizedComputedFields($computedNames);
        $params['fields'] = array_merge($params['fields'], $computed->columns($selectedComputed));
        $this->clause->orderBy = $computed->rewriteOrderBy($this->clause->orderBy, $selectedComputed);

        $this->queryBuilder->columns($params['fields']);
        $this->queryBuilder->groupBy($this->clause->groupBy);
        $this->queryBuilder->orderBy($this->clause->orderBy);
        $this->queryBuilder->where($this->clause->where, $this->clause->getBindParams());
        if ($this->clause->having !== null && $this->clause->having !== '') {
            $this->queryBuilder->having($this->clause->having);
        }

        // A service filter may bind the calling client (ServiceAcl, D-068); the
        // members-only group rule binds the user, also in join conditions (D-083).
        $aclBind = isset($params['aclBind']) && is_array($params['aclBind']) ? $params['aclBind'] : [];
        if (!empty($params['aclWhere'])) {
            $this->queryBuilder->andWhere($params['aclWhere'], $aclBind);
        } elseif (!empty($aclBind)) {
            $this->queryBuilder->setBindParams($aclBind, true);
        }

        // if pagination params are set then set them up
        if (isset($params['limit']) && !empty($params['limit'])) {
            if (isset($params['offset']) && !empty($params['offset'])) {
                $this->queryBuilder->limit($params['limit'], $params['offset']);
            } else {
                $this->queryBuilder->limit($params['limit']);
            }
        }

        $GLOBALS['logger']->debug($this->queryBuilder->getPhql());
    }

    /**
     * The computed fields (Workspaces D-013) of the queried model.
     *
     * @return ComputedColumns
     */
    protected function getComputedColumns()
    {
        return new ComputedColumns(
            $this->modelAlias,
            $this->di->get('metaManager')->getComputedFields($this->modelAlias)
        );
    }

    /**
     * Take the computed fields out of the requested fields and return the ones to select: those requested, or all of
     * them for a default select, plus any the sort names (it orders by their column alias). A grouped or counted
     * select gets none by default: their correlated subqueries are not grouped columns.
     *
     * @param  array           $params   Requested params; its `fields` lose the computed ones.
     * @param  ComputedColumns $computed
     * @return array Names of the computed fields to select.
     */
    protected function takeComputedFields(array &$params, ComputedColumns $computed)
    {
        if (isset($params['fields']) && !empty($params['fields']) && is_array($params['fields'])) {
            list($params['fields'], $names) = $computed->extract($params['fields']);
        } elseif (empty($params['count']) && empty($this->clause->groupBy)) {
            $names = $computed->names();
        } else {
            $names = [];
        }

        return array_values(array_unique(array_merge($names, $computed->namedInOrderBy($this->clause->orderBy))));
    }

    /**
     * Keep the computed fields the current user may read (Acl::isFieldActionAllowed, Workspaces D-013).
     *
     * @param  array $names
     * @return array
     */
    protected function authorizedComputedFields(array $names)
    {
        if (!$this->di->has('acl')) {
            return $names;
        }

        $acl = $this->di->get('acl');

        return array_values(array_filter($names, function ($name) use ($acl) {
            return $acl->isFieldActionAllowed($this->modelAlias, $name, 'get');
        }));
    }

    /**
     * Discard SELECT columns the current user may not read (field ACL).
     *
     * When fields were explicitly requested, denied columns 403 instead of
     * silent omit. Default/full selects omit denied columns quietly.
     *
     * @param  array $params
     * @return void
     * @throws \Gaia\Exception\Access
     */
    protected function filterFieldsByAcl(array &$params)
    {
        if (!$this->di->has('acl') || empty($params['fields']) || !is_array($params['fields'])) {
            return;
        }

        $params['fields'] = $this->di->get('acl')->filterAuthorizedFields(
            $this->modelAlias,
            $params['fields'],
            'get'
        );
    }

    /**
     * This function call clause class functions in order to prepare clauses for query.
     *
     * @param $params
     * @param \Gaia\Core\MVC\Models\Query $query
     */
    public function prepareClauses($params, $query)
    {
        $this->clause->prepareWhere($params['where'], $query);
        $this->clause->prepareOrderBy($params['sort'], $params['order']);

        //set these clauses when only when list of models are requested.
        if (!$this->modelId) {
            $this->clause->prepareGroupBy($params['groupBy']);
            $this->clause->prepareHaving($params['having']);
        }
    }

    /**
     * This function set fields for query. If user defined some fields in request, then
     * those fields are retrieved. If not requested than all fields of model, alongwith
     * relationship fields (if rels are given), are retrieved from database.
     *
     * @param array                              $params       Array of requested params.
     * @param \Gaia\Core\MVC\Models\Relationship $relationship
     */
    public function setFieldsForQuery(&$params, $relationship)
    {
        $moduleFields = $this->getModelFields();

        if (isset($params['fields']) && !empty($params['fields'])) {
            $params['fields'] = $this->setRelatedFields($params['fields'], $params['rels']);
        } elseif (isset($params['addRelFields']) && !empty($params['addRelFields'])) {
            $params['fields'] = $moduleFields;
        } else {
            $params['fields'] = array_merge($moduleFields, $relationship->getRelationshipFields());
        }
    }

    /**
     * This function is called when user requested some specific fields. In this function we're appending alaises
     * against the relationship field name (if requested) and also adding "id" field for the relationship if it is
     * not requested in order to fetch the related model properly.
     *
     * @method setRelatedFields
     * @param  $fields Array of fields.
     * @param  $rels   Array containing the requested relationships.
     * @return array
     */
    protected function setRelatedFields($fields, $rels)
    {
        $updatedFields = $fields;

        foreach ($rels as $relName) {
            $relMeta = $this->di->get('metaManager')->getRelationshipMeta($this->modelAlias, $relName);
            // Set alias for relationships e.g. members.username => members.username AS members_username.
            foreach ($fields as $field) {
                if (str_contains(strtoupper($field), 'AS')) {
                    list($fieldName) = explode(" ", $field);
                    $alias = str_replace(".", "_", $fieldName);
                    $temp = "{$fieldName} AS {$alias}";
                    $updatedFields[array_search($field, $updatedFields)] = $temp;
                } elseif (str_contains($field, $relName) && !str_contains($field, '*')) {
                    $alias = str_replace(".", "_", $field);
                    $temp = "{$field} AS {$alias}";
                    $updatedFields[array_search($field, $updatedFields)] = $temp;
                }
            }
            // If addIdField is true, then add the id field to the fields array.
            $addIdField = isset($relMeta['addIdField']) ? $relMeta['addIdField'] : true;
            if ($addIdField) {
                // Check if user has requested "id" against the related model, if not then set it.
                $relatedIdField = "{$relName}.id";
                if (!in_array($relatedIdField, $fields)) {
                    $relatedIdAlias = str_replace(".", "_", $relatedIdField);
                    $updatedFields[] = "{$relatedIdField} AS {$relatedIdAlias}";
                }
            }
        }
        return $updatedFields;
    }

    /**
     * This function returns the fields in the current model, without its system fields.
     *
     * @return array
     */
    public function getModelFields()
    {
        $metadata = $this->di->get('metaManager')->getModelMeta($this->modelAlias);
        // System fields are never selected for an API read (D-071).
        $fields = array_values(array_diff($metadata[MetaData::MODELS_ATTRIBUTES], Manager::systemFieldsOf($metadata)));
        foreach ($fields as &$field) {
            $field = $this->modelAlias . '.' . $field;
        }
        return $fields;
    }

    /**
     * If we want to do some work before setting up query, then we have to put that
     * logic inside this function and call that function in setQuery method.
     *
     * @param array $params Array of requested params.
     */
    public function beforePrepareQuery(array &$params)
    {
        // Check if user has requested "id", if not then set it.
        if (is_array($params['rels']) && !in_array("{$this->modelAlias}.id", $params['fields'])) {

            // if rels is given and id without its module is given e.g 'Module.id' is
            // not given then delete that id field and create 'Module.id' field
            $idIndex = array_search('id', $params['fields']);
            if ($idIndex) {
                unset($params['fields'][$idIndex]);
            }

            array_push($params['fields'], "{$this->modelAlias}.id");
        }
    }

    /**
     * This function returns query builder of Phalcon.
     *
     * @return \Phalcon\Mvc\Model\Query\Builder
     */
    public function getPhalconQueryBuilder()
    {
        return $this->queryBuilder;
    }

    /**
     * This function returns query object of Phalcon.
     *
     * @return \Phalcon\Mvc\Model\Query
     */
    public function getPhalconQuery()
    {
        return $this->queryBuilder->getQuery();
    }

    /**
     * This function set clause object.
     *
     * @param \Gaia\Core\MVC\Models\Query\Clause $clause
     */
    public function setClause($clause)
    {
        if ($clause instanceof Clause) {
            $this->clause = $clause;
        }
    }

    /**
     * This function returns clause object of query.
     *
     * @return \Gaia\Core\MVC\Models\Query\Clause
     */
    public function getClause()
    {
        return $this->clause;
    }
}
