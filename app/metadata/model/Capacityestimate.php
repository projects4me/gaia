<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One capacity estimate of a workflow (PP-018, Capacity D-002): the verdict the Publish dialog shows before an admin
 * publishes. Created by `POST` with `workflowId` and `workflowVersionId` (null = the draft); capacityestimateBehavior
 * computes the estimate synchronously (it only reads) and stores it in `verdict`. Read with `GET`, never changed or
 * deleted by a request; the retention cleanup removes rows after 30 days. Rights are those of Workflowdryrun
 * (workflow.get to read, workflow.update to create; a user reads their own estimates).
 *
 * The `verdict` JSON is CapacityEstimator's result: {expectedRunsPerDay, peak: {hour, runs}, lanes: {<lane>:
 * {secondsAtPeak, percentOfCapacity}}, quotas: [{connector, connectionId, callsAtPeak, limit, percent}],
 * dbWritesPerDay, dbWritePercent, verdict (fits | near | exceeds), advice: [text], notes: [text]}.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Capacityestimate'] = array(
    'tableName' => 'capacity_estimates',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_CAPACITY_ESTIMATES_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'workflowId' => array(
            'name' => 'workflowId',
            'label' => 'LBL_CAPACITY_ESTIMATES_WORKFLOW',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'workflowVersionId' => array(
            'name' => 'workflowVersionId',
            'label' => 'LBL_CAPACITY_ESTIMATES_WORKFLOW_VERSION',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'verdict' => array(
            'name' => 'verdict',
            'label' => 'LBL_CAPACITY_ESTIMATES_VERDICT',
            'type' => 'text',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_CAPACITY_ESTIMATES_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_CAPACITY_ESTIMATES_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_CAPACITY_ESTIMATES_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_CAPACITY_ESTIMATES_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_CAPACITY_ESTIMATES_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'workflowId' => 'index',
        'dateCreated' => 'index',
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
            'createdBy' => array(
                'primaryKey' => 'createdUser',
                'relatedModel' => '\\Gaia\\MVC\\Models\\User',
                'relatedKey' => 'id'
            ),
        ),
    ),
    'behaviors' => array(
        'dateCreatedBehavior',
        'dateModifiedBehavior',
        'createdUserBehavior',
        'softDeleteBehavior',
        'capacityestimateBehavior',
    ),
    'acl' => [
        'permissions' => [
            'get' => 'workflow.get',
            'create' => 'workflow.update',
        ],
        // An estimate shows a workflow's load, so a user reads the ones they started.
        'assignment' => [
            'field' => 'createdUser',
            'condition' => 'Capacityestimate.createdUser=:userId:'
        ],
    ],
);

return $models;
