<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One dry run of a workflow (PP-018, Workflows D-014): the request to walk its draft or one of its versions against a
 * sample without side effects, and the trace once the `workflow.dryrun` job has run. Created by `POST` (workflowdryrunBehavior
 * validates it and builds the trigger payload under the caller's rights; WorkflowDryRunQueueComponent queues the job in
 * the save's transaction), read with `GET`, never changed or deleted by a request. A schedule removes rows older than
 * seven days. Reads are authorized by workflow.get and creates by workflow.update (permission map, RBAC D-075); a
 * user reads the dry runs they started.
 *
 * The `result` JSON is the WorkflowDryRun trace. Besides the steps it has `egress` (one entry per recorded external
 * request: stepId, connectionId, connector, operation, fields: [{path, value}], values masked as the request preview is)
 * and `cost` (durationMs, dbWrites, externalCalls, payloadBytes, totalled over the steps; each step has its own `cost`).
 * Results stored before these keys existed lack them (DryRunReport, Workflows D-013).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
$models['Workflowdryrun'] = array(
    'tableName' => 'workflow_dry_runs',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'workflowId' => array(
            'name' => 'workflowId',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_WORKFLOW',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'source' => array(
            'name' => 'source',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_SOURCE',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'sample' => array(
            'name' => 'sample',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_SAMPLE',
            'type' => 'text',
            'null' => false,
        ),
        'outcomes' => array(
            'name' => 'outcomes',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_OUTCOMES',
            'type' => 'text',
            'null' => true,
        ),
        'payload' => array(
            'name' => 'payload',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_PAYLOAD',
            'type' => 'text',
            'null' => true,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_STATUS',
            'type' => 'varchar',
            'length' => '10',
            'null' => false,
            'default' => 'queued',
        ),
        'result' => array(
            'name' => 'result',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_RESULT',
            'type' => 'text',
            'null' => true,
        ),
        'error' => array(
            'name' => 'error',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_ERROR',
            'type' => 'text',
            'null' => true,
        ),
        'createdUser' => array(
            'name' => 'createdUser',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_CREATED_USER',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'createdUserName' => array(
            'name' => 'createdUserName',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_CREATED_USER_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => false,
            'linkedTo' => 'createdUser'
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_WORKFLOW_DRY_RUNS_DELETED',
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
        'workflowdryrunBehavior',
    ),
    'acl' => [
        'permissions' => [
            'get' => 'workflow.get',
            'create' => 'workflow.update',
        ],
        // A dry run shows a record's values, so a user reads the ones they started.
        'assignment' => [
            'field' => 'createdUser',
            'condition' => 'Workflowdryrun.createdUser=:userId:'
        ],
    ],
);

return $models;
