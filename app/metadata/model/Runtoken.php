<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One position of a workflow run: the node a branch of the run is at and its state (Workflows D-004). A run holds one
 * token per active branch; a token that forks names its parent, and a token on its way to a join names the join node.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */

$models['Runtoken'] = array(
    'tableName' => 'run_tokens',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_RUN_TOKENS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'runId' => array(
            'name' => 'runId',
            'label' => 'LBL_RUN_TOKENS_RUN_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'nodeId' => array(
            'name' => 'nodeId',
            'label' => 'LBL_RUN_TOKENS_NODE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        // active, waiting, arrived, done or cancelled (TokenStatus)
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_RUN_TOKENS_STATUS',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'parentTokenId' => array(
            'name' => 'parentTokenId',
            'label' => 'LBL_RUN_TOKENS_PARENT_TOKEN_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'joinNodeId' => array(
            'name' => 'joinNodeId',
            'label' => 'LBL_RUN_TOKENS_JOIN_NODE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_RUN_TOKENS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_RUN_TOKENS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_RUN_TOKENS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        // The engine looks up a run's tokens by state (the active ones, the ones arrived at a join).
        'runId_status' => array(
            'type' => 'index',
            'columns' => array('runId', 'status'),
        ),
    ),
    'foriegnKeys' => array(

    ),
    'triggers' => array(

    ),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'run' => array(
                'primaryKey' => 'runId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowrun',
                'relatedKey' => 'id'
            ),
            'parentToken' => array(
                'primaryKey' => 'parentTokenId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Runtoken',
                'relatedKey' => 'id'
            ),
        ),
    ),
    'behaviors' => array(
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'softDeleteBehavior'
    ),
    'acl' => [
        'groups' => ['Project'],
        'groupKeys' => [
            'Project' => [
                'paths' => [
                    [
                        'relatedModel' => 'Workflowrun',
                        'localKey' => 'runId',
                        'relatedKey' => 'id',
                        'projectField' => 'projectId',
                    ],
                ],
            ],
        ],
    ],
);

return $models;
