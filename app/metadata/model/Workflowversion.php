<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One published version of a workflow (PP-015, Workflows D-001): the graph that was activated, numbered per workflow.
 * Created only by publishing (`POST {workflowId}`; workflowversionBehavior fills the rest through WorkflowPublisher)
 * and never changed or deleted, so there is no auditBehavior and no softDeleteBehavior. Reads are authorized by
 * workflow.get and creates by workflow.update (permission map, RBAC D-075).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Workflowversion'] = array(
    'tableName' => 'workflow_versions',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_WORKFLOW_VERSIONS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'workflowId' => array(
            'name' => 'workflowId',
            'label' => 'LBL_WORKFLOW_VERSIONS_WORKFLOW',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'number' => array(
            'name' => 'number',
            'label' => 'LBL_WORKFLOW_VERSIONS_NUMBER',
            'type' => 'int',
            'null' => false,
        ),
        'graph' => array(
            'name' => 'graph',
            'label' => 'LBL_WORKFLOW_VERSIONS_GRAPH',
            'type' => 'text',
            'null' => false,
        ),
        'graphHash' => array(
            'name' => 'graphHash',
            'label' => 'LBL_WORKFLOW_VERSIONS_GRAPH_HASH',
            'type' => 'varchar',
            'length' => '64',
            'null' => false,
        ),
        'transformCatalogVersion' => array(
            'name' => 'transformCatalogVersion',
            'label' => 'LBL_WORKFLOW_VERSIONS_TRANSFORM_CATALOG_VERSION',
            'type' => 'int',
            'null' => true,
        ),
        'publishedBy' => array(
            'name' => 'publishedBy',
            'label' => 'LBL_WORKFLOW_VERSIONS_PUBLISHED_BY',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'publishedAt' => array(
            'name' => 'publishedAt',
            'label' => 'LBL_WORKFLOW_VERSIONS_PUBLISHED_AT',
            'type' => 'datetime',
            'null' => false,
        ),
        // The capacity check at publish (PP-018 §6.3): the estimate and who confirmed a load near the limit, or
        // {verdict: unknown, error} when the estimator failed. Null on versions published before the check.
        'capacityVerdict' => array(
            'name' => 'capacityVerdict',
            'label' => 'LBL_WORKFLOW_VERSIONS_CAPACITY_VERDICT',
            'type' => 'text',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_WORKFLOW_VERSIONS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        // One row per number: a second publish of the same number fails here.
        'workflowId_number' => array(
            'type' => 'unique',
            'columns' => array('workflowId', 'number'),
        ),
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'workflow' => array(
                'primaryKey' => 'workflowId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflow',
                'relatedKey' => 'id'
            ),
            'publisher' => array(
                'primaryKey' => 'publishedBy',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id'
            ),
        ),
    ),
    'behaviors' => array(
        'workflowversionBehavior',
    ),
    'acl' => [
        'permissions' => [
            'get' => 'workflow.get',
            'create' => 'workflow.update',
        ],
    ],
);

return $models;
