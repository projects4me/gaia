<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Core\MVC\Models;

use Phalcon\Mvc\Model as PhalconModel;
use Phalcon\Mvc\Model\MetaData;
use Gaia\Libraries\Utils\Util;
use Gaia\Core\MVC\Models\Query;
use Gaia\Core\MVC\Models\DataExtractor;
use Gaia\Core\MVC\Models\Query\ManyToManyDeferral;
use Gaia\Core\MVC\Models\Query\ManyToManyFilter;
use Gaia\Core\MVC\Models\Query\Meta as QueryMeta;
use Gaia\Core\MVC\Models\Query\Params as QueryParams;
use Gaia\Core\MVC\Models\Relationships\HasMany;
use Gaia\Core\MVC\Models\Relationships\HasManyToMany;
use Gaia\Core\MVC\Models\ResultStream;

/**
 * This class is the base model in the the application and is used to
 * overwrite the default functionality of Phalcon\Mvc\Model in order to
 * introduce manual meta-data extensions along with other changes
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Foundation\Mvc
 * @category Model
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
#[\AllowDynamicProperties]
class Model extends PhalconModel
{
    /**
     * This is the model metadata
     *
     * @var array
     */
    protected $metadata;

    /**
     * The alias of the current model
     *
     * @var string
     */
    public $modelAlias;

    /**
     * This flag maintains if the model was changed.
     *
     * @var bool
     */
    public $isChanged = false;

    /**
     * The audit information of a change was made in th model
     *
     * @var
     */
    public $audit;

    /**
     * This is the query for this model, we are using this to allow behaviors to make changes if required.
     *
     * @var \Gaia\Core\MVC\Models\Query
     */
    protected $query;

    /**
     * This contains all information related to relationship of the model.
     *
     * @var \Gaia\Core\MVC\Models\Relationship
     */
    protected $relationship;

    /**
     * This is the new id that is being inserted in the system.
     *
     * @var string
     */
    public $newId;

    /**
     * Flag decides whether to execute hasManyToMany relationship queries
     * separately or not.
     *
     * @var bool
     */
    protected $splitQueries = true;

    /**
     * When true, executeModel() uses the dbUnbuffered PDO adapter and returns
     * a ResultStream instead of a Phalcon Resultset, avoiding full dataset
     * buffering in memory. Override in child models to opt in.
     *
     * @var bool
     */
    protected $unbufferedExecution = false;

    /**
     * This contains behaviors that are required by the model.
     *
     * @var array
     */
    protected $requiredBehaviors = [];

    /**
     * This contains behaviors that are attached to the model.
     *
     * @var array
     */
    protected $attachedBehaviors = [];

    /**
     * The action to be performed on the model.
     *
     * @var string|null
     */
    protected $action = null;

    /**
     * This method is called only once when the model is created. We are loading
     * all behaviors related to model once.
     *
     * @return void
     */
    public function initialize()
    {
        $metadata = $this->getMetaData();

        // The ORM reads its metadata from metaData() (Gaia's model metadata), keyed by the table, so set the table
        // first: initialize() runs before onConstruct(). metaData() already lists the columns the ORM never writes
        // (generated or 'ormWrite' => false); naming them here as well keeps them skipped whatever the metadata source.
        $this->setSource($metadata['tableName']);
        $skipWrite = array_keys(array_merge(
            $metadata[MetaData::MODELS_AUTOMATIC_DEFAULT_INSERT] ?? array(),
            $metadata[MetaData::MODELS_AUTOMATIC_DEFAULT_UPDATE] ?? array()
        ));
        if (!empty($skipWrite)) {
            $this->skipAttributes($skipWrite);
        }

        $this->setRequiredBehaviors($metadata);
        $this->loadBehaviors($this->getRequiredBehaviors());
    }

    /**
     * For some reason the tableName being set in the function metaData gets
     * overridden so we are setting the table again when the object is being
     * constructed
     *
     * @return void
     */
    public function onConstruct()
    {
        $this->modelAlias = $this->getModelName();

        $metadata = $this->getMetaData();
        $this->setSource($metadata['tableName']);
        $this->metadata = $metadata;

        $this->keepSnapshots(true);
    }

    /**
     * This function is used in order to load the different behaviors that this model is
     * set to use.
     *
     * @param  array $behaviors
     * @return void
     */
    public function loadBehaviors($behaviors)
    {
        foreach ($behaviors as $behavior) {
            $behaviorClass = '\\Gaia\\MVC\\Models\\Behaviors\\' . $behavior;
            $this->addBehavior(new $behaviorClass());
            $this->attachedBehaviors[] = $behavior;
        }
    }

    /**
     * This function is an alternate of \Phalcon\Mvc\Model::find
     * This RestController must use this function instead of find so that we can
     * support the default pagination, sorting, filtering and relationships
     *
     * @param  array $params
     * @return array
     * @throws \Gaia\Exception\InternalError
     * @todo   remove the relationship preload to all
     */
    public function read(array $params)
    {
        $this->action = 'read';
        $params = QueryParams::withDefaults($params);
        $this->query = $this->instantiateQuery($this->modelAlias, $params);
        $this->query->prepareClauses($params, $this->query);

        $this->relationship = $this->bootstrapRelationship($params);
        $this->relationship->loadRequestedRelationships($params['rels']);
        $this->relationship->setRelationshipFields($params['rels'], $this->query);

        $this->fireEvent('beforeJoins');
        $this->relationship->prepareJoinsForQuery($params['rels'], $this->modelAlias, $this->query->getPhalconQueryBuilder());

        $this->query->prepareReadQuery($this->getModelPath(), $params, $this->relationship);
        $this->fireEvent("beforeQuery");

        $resultSets = $this->executeQuery($params, 'prepareReadQuery');

        $this->fireEvent("afterQuery");

        return $resultSets;
    }

    /**
     * This function is an alternate of \Phalcon\Mv\Model::find
     * This RestController must use this function instead of find so that we can
     * support the default pagination, sorting, filtering and relationships
     *
     * @param  array $params
     * @return array
     * @throws \Gaia\Exception\InternalError
     */
    public function readAll(array $params)
    {
        $this->action = 'readAll';
        $params = QueryParams::withDefaults($params);
        $this->fireEvent("beforeRead");

        $this->query = $this->instantiateQuery($this->modelAlias, $params);
        $this->query->prepareClauses($params, $this->query);

        // Many-to-many relationships are read for the page's records afterwards, so their rows never multiply the
        // records the limit counts (Tags D-002).
        $deferral = new ManyToManyDeferral(new ManyToManyFilter($this->di));
        $deferredRels = $deferral->deferredRels($this->modelAlias, $params, $this->unbufferedExecution);
        $params = $deferral->withoutRels($params, $deferredRels);

        $this->relationship = $this->bootstrapRelationship($params);
        $this->relationship->loadRequestedRelationships($params['rels']);
        $this->relationship->setRelationshipFields($params['rels'], $this->query);

        $this->fireEvent('beforeJoins');
        $this->relationship->prepareJoinsForQuery($params['rels'], $this->modelAlias, $this->query->getPhalconQueryBuilder());

        $this->query->prepareReadAllQuery($this->getModelPath(), $params, $this->relationship);
        $this->fireEvent("beforeQuery");
        $resultSets = $this->executeQuery($params, 'prepareReadAllQuery', empty($deferredRels));

        if (!empty($deferredRels)) {
            $baseModelIds = $deferral->extractBaseModelIds($resultSets['baseModel'], $this->modelAlias);
            foreach ($deferredRels as $relName) {
                if (!empty($baseModelIds)) {
                    $resultSets[$relName] = $this->executeHasManyRel($relName, $params, $baseModelIds);
                }
            }
        }

        $this->fireEvent("afterQuery");

        return $resultSets;
    }

    /**
     * This function is an alternate of \Phalcon\Mv\Model::getRelated
     * This RestController must use this function instead of find so that we can
     * support the default pagination, sorting, filtering and relationships
     *
     * @param  array $params
     * @return array
     * @throws \Gaia\Exception\InternalError
     */
    public function readRelated(array $params)
    {
        $this->action = 'readRelated';
        $params = QueryParams::withDefaults($params);
        $related = $params['related'];
        $params['rels'] = array($related);

        // Set the fields
        $params['fields'] = $related . '.*';
        if (isset($params['fields']) && !empty($params['fields'])) {
            $params['fields'] = $params['fields'];
        }

        $this->query = $this->instantiateQuery($this->modelAlias, $params);

        $this->relationship = $this->bootstrapRelationship($params);
        $this->relationship->loadRequestedRelationships($params['rels']);
        $this->relationship->setRelationshipFields($params['rels'], $this->query);

        $this->fireEvent('beforeJoins');
        $this->relationship->prepareJoinsForQuery($params['rels'], $this->modelAlias, $this->query->getPhalconQueryBuilder());

        $this->query->prepareReadQuery($this->getModelPath(), $params, $this->relationship);

        $this->fireEvent("beforeQuery");
        $resultSets = $this->executeQuery($params, 'prepareReadQuery', false);

        $this->fireEvent("afterQuery");

        return $resultSets;
    }

    /**
     * This function is called inside read or readAll method in order to perform queries. If
     * splitQueries flag is set to true and there are clauses for related model having type of
     * hasManyToMany, then those related models are fetched first and then base model. After that
     * the remaining related models (hasManyToMany) are fetched.
     *
     * @param array  $params
     * @param string $typeOfQueryToPerfrom This is type of query to be performed on model.
     * @param bool   $splitQuery
     */
    public function executeQuery($params, $typeOfQueryToPerform, $splitQueryParam = true)
    {
        $splitQuery = ($this->splitQueries && $splitQueryParam) ? $this->passSplittingChecks($params) : false;
        $query = $this->getQuery();
        $relationship = $this->getRelationship();

        $resultSets = [];

        if ($splitQuery) {
            //retain original params
            $parameters = $params;

            //Name of hasManyToMany relationships that are requested
            $hasManyToManyRels = $relationship->getRelationshipsByType('hasManyToMany');
            $hasManyToMany = new HasManyToMany($this->di);

            foreach ($hasManyToManyRels as $relName) {
                $relMeta = $relationship->getRelationship($relName);
                $hasManyToMany->setFields($parameters, $relName, $relMeta, $hasManyToManyRels);
            }

            //array of filtered relationships
            $filteredRels = $query->getClause()->getFilteredRels($relationship, $params['where']);

            //loop each filtered hasManyToMany relationship and execute it.
            foreach ($filteredRels as $filteredRel) {
                if (in_array($filteredRel, $hasManyToManyRels)) {
                    $resultSets[$filteredRel] = $this->executeHasManyRel($filteredRel, $parameters);

                    //unsetting executed relationship
                    $index = array_search($filteredRel, $parameters['rels']);
                    unset($parameters['rels'][$index]);
                }
            }

            //unset remaining hasManyToMany rels and its fields from params
            $relsToBeExecuted = [];
            foreach ($hasManyToManyRels as $rel) {
                if (!in_array($rel, $filteredRels)) {
                    $index = array_search($rel, $parameters['rels']);
                    unset($parameters['rels'][$index]);
                    $relsToBeExecuted[] = $rel;
                }
            }

            //Execute Base Model
            $clause = $query->getClause();
            $this->query = $this->instantiateQuery($this->modelAlias, $parameters);
            $this->query->setClause($clause);
            $this->relationship = $this->bootstrapRelationship($parameters);
            $this->relationship->loadRequestedRelationships($parameters['rels']);
            $this->relationship->setRelationshipFields($parameters['rels'], $this->query);
            $this->fireEvent('beforeJoins');
            $this->relationship->prepareJoinsForQuery($parameters['rels'], $this->modelAlias, $this->query->getPhalconQueryBuilder());
            $this->query->{ $typeOfQueryToPerform}($this->getModelPath(), $parameters, $this->relationship);
            $this->fireEvent('beforeQuery');
            $resultSets['baseModel'] = $this->executeModel($this->query);
            $baseModelIds = DataExtractor::extractModelIds($resultSets['baseModel']);

            //Execute remaining hasManyToMany rels
            foreach ($relsToBeExecuted as $relName) {
                $resultSets[$relName] = $this->executeHasManyRel($relName, $parameters, $baseModelIds);
            }
        } else {
            $resultSets['baseModel'] = $this->executeModel($this->query);
        }

        return $resultSets;
    }

    /**
     * This function executes hasManyToMany relationships.
     *
     * @param  string $relName      Name of relationship.
     * @param  array  $parameters
     * @param  array  $baseModelIds
     * @return \Phalcon\Mvc\Model\ResultsetInterface
     */
    public function executeHasManyRel($relName, &$parameters, $baseModelids = null)
    {
        $relParams = [];
        $keys = array_keys($parameters);
        $relParams = array_fill_keys($keys, $relParams);
        $baseModelQuery = $this->getQuery();
        $baseModelRelationship = $this->getRelationship();

        //Get relationship object
        $relationship = $this->instantiateRelationship();

        //Get all where clauses related to relationship (without processing of where).
        $whereClauses = $baseModelQuery->getClause()->getWhereClause('original', $relName);

        //Get information related to relationship.
        $relMeta = $baseModelRelationship->getRelationship($relName);
        $secondaryModelName = Util::extractClassFromNamespace($relMeta['secondaryModel']);
        $relatedModelName = Util::extractClassFromNamespace($relMeta['relatedModel']);

        //Prepare where for relationship; read for given base records, the relationship is read whole.
        $hasManyToManyRel = new HasManyToMany($this->di);
        if ($whereClauses && $baseModelids === null) {
            $whereClause = $hasManyToManyRel->prepareWhere($relMeta, $whereClauses);
            $relParams['where'] = $whereClause;
        }

        //We need to join related model, that's why related model added in rels.
        $relParams['rels'] = [$relatedModelName];

        $query = $this->instantiateQuery($secondaryModelName, $relParams);
        $query->prepareClauses($relParams, $query);

        //If model is executed first then update relationship model where with model ids.
        if ($baseModelids) {
            $query->getClause()->updateRelatedWhere($baseModelids, $relMeta, $relatedModelName);
        }

        //Prepare Join for model
        $hasManyRel = new HasMany($this->di);
        $relMeta['relatedKey'] = $relMeta['lhsKey'];
        $hasManyRel->prepareJoin($relatedModelName, $relMeta, $secondaryModelName, 'left', $query->getPhalconQueryBuilder(), null, ['key' => $relatedModelName, 'keyToReplace' => "$relName$relatedModelName"]);

        //set default fields for relationship
        $relationship->setRelationshipFields($relParams['rels'], $query);

        //get all requested fields related to relationship.
        $relParams['fields'] = $hasManyToManyRel->getFields($relName);

        
        // Execute Relationship.
        $query->prepareReadAllQuery($relMeta['secondaryModel'], $relParams, $relationship);
        $this->fireEvent('beforeQuery');
        $result = $this->executeModel($query);
        $this->fireEvent('afterQuery');

        //Update Base model where clause (only when the relationship is read before the base model)
        $relWheres = ($baseModelids === null) ? $baseModelQuery->getClause()->getWhereClause('translated', $relName) : [];
        foreach ($relWheres as $relWhere) {
            $ids = DataExtractor::extractRelIds($relatedModelName, $result, $relMeta['rhsKey']);
            $baseModelQuery->getClause()->updateBaseWhereWithIds($ids, $relMeta, $this->modelAlias, $relWhere);
        }

        return $result;
    }

    /**
     * Executes the query via ORM (default) or unbuffered PDO (@see $unbufferedExecution).
     *
     * @param  \Gaia\Core\MVC\Models\Query $query
     * @return \Phalcon\Mvc\Model\ResultsetInterface|ResultStream
     */
    protected function executeModel($query)
    {
        $phalconQuery = $query->getPhalconQuery();

        return $phalconQuery->execute();
    }

    /**
     * Runs the compiled SQL through the unbuffered PDO adapter and returns
     * a forward-only ResultStream cursor.
     *
     * @param  \Phalcon\Mvc\Model\Query $phalconQuery
     * @return ResultStream
     */
    private function executeUnbuffered($phalconQuery)
    {
        $sqlData = $phalconQuery->getSql();
        $pdo     = $this->getDI()->get('dbUnbuffered');
        $pdo->query($this->getDI()->get('dialect')->setModelIdentifier($this->query->modelId));
        $cursor  = $pdo->query(
            $sqlData['sql'],
            $sqlData['bind']      ?? [],
            $sqlData['bindTypes'] ?? []
        );

        return new ResultStream($cursor, $this->modelAlias);
    }

    /**
     * This function is used to load all kind of things related to relationship of a model.
     *
     * @param array $params
     */
    protected function bootstrapRelationship($params)
    {
        $relationship = $this->instantiateRelationship();
        $metadata = $this->di->get('metaManager')->getModelMeta($this->modelAlias);
        $relationship->prepareDefaultRels($params);
        $relationship->loadRelationships($metadata['relationships']);
        $relationship->verifyRelationships($params['rels']);
        // Record-scope conditions on joined rows (Acl, RBAC D-083).
        foreach ($params['aclRelWhere'] ?? [] as $relName => $condition) {
            $relationship->addRelConditions($relName, '(' . $condition . ')');
        }
        return $relationship;
    }

    /**
     * This function verify all checks for splitting of a query.
     *
     * @param  array $params
     * @return boolean
     */
    protected function passSplittingChecks($params)
    {
        $queryMeta = $this->instantiateQueryMeta();
        $queryMeta->loadQueryMeta($params, $this->getQuery(), $this->getRelationship());

        $checksPassed = false;

        if (($queryMeta->getTotalNumberOfRelationship() <= 3 && $queryMeta->getTotalHasManyToManyRels() > 4)
            && !(in_array("OR", $queryMeta->getOperators()))
            && !($queryMeta->checkQueryHasSort())
            && !($queryMeta->checkQueryHasGroupBy())
            && !($queryMeta->checkQueryHasAggregateFunctions())
            && !($queryMeta->checkQueryHasExclusiveConditions())
        ) {
            $checksPassed = true;
        }

        return $checksPassed;
    }

    /**
     * This function return path of current model.
     *
     * @return string
     */
    public function getModelPath()
    {
        return get_class($this);
    }

    /**
     * This function return new Query object.
     *
     * @param  string $modelName
     * @param  array  $params
     * @return \Gaia\Core\MVC\Models\Query
     */
    public function instantiateQuery($modelName, $params)
    {
        $id = isset($params['id']) ? $params['id'] : null;
        $query = new Query($this->getDI(), $modelName, $id);
        return $query;
    }

    /**
     * This function return new Relationship object.
     *
     * @return \Gaia\Core\MVC\Models\Relationship
     */
    public function instantiateRelationship()
    {
        $relationship = new Relationship($this->getDI());
        return $relationship;
    }

    /**
     * This function returns relationship object.
     *
     * @return \Gaia\Core\MVC\Models\Relationship
     */
    public function getRelationship()
    {
        return $this->relationship;
    }

    /**
     * This function returns query object.
     *
     * @return \Gaia\Core\MVC\Models\Query
     */
    public function getQuery()
    {
        return $this->query;
    }

    /**
     * This function return new Query Metadata object.
     *
     * @return \Gaia\Core\MVC\Models\Query\Meta
     */
    public function instantiateQueryMeta()
    {
        $queryMeta = new QueryMeta($this->getDI());
        return $queryMeta;
    }

    /**
     * This function returns model name.
     *
     * @return string
     */
    public function getModelName()
    {
        return Util::extractClassFromNamespace($this->getModelPath());
    }

    /**
     * This function returns metadata of model.
     *
     * @return Array
     */
    public function getMetaData()
    {
        return $this->getDI()->get('metaManager')->getModelMeta($this->getModelName());
    }

    /**
     * Phalcon's models metadata service calls this instead of introspecting the table (Phalcon 5 honours it when
     * the method exists), so a request never queries the schema. It returns the ORM entries (MetaData::MODELS_*) of
     * Gaia's model metadata, the same source the migrations build the schema from; ModelMetadataParityTest keeps
     * the two in step.
     *
     * @return array
     */
    public function metaData()
    {
        return $this->getDI()->get('metaManager')->getOrmMetaData($this->getModelName());
    }

    /**
     * This function is used to set the behaviors, required by the model.
     *
     * @param array $metadata
     */
    public function setRequiredBehaviors($metadata)
    {
        if (isset($metadata['behaviors']) && !empty($metadata['behaviors']) && (count($this->requiredBehaviors) == 0)) {
            $this->requiredBehaviors = $metadata['behaviors'];
        }
    }

    /**
     * This function returns array of requiredBehaviors.
     *
     * @return array
     */
    public function getRequiredBehaviors()
    {
        return $this->requiredBehaviors;
    }

    /**
     * This function returns array of attachedBehaviors.
     *
     * @return array
     */
    public function getAttachedBehaviors()
    {
        return $this->attachedBehaviors;
    }
}
