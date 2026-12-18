<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * One run of a workflow for an event: written by the workflow engine (RunJournal), read through the API.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Metadata
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */

$models['Workflowrun'] = array(
    'tableName' => 'workflow_runs',
    'fts' => false,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_WORKFLOW_RUNS_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true,
        ),
        'workflowId' => array(
            'name' => 'workflowId',
            'label' => 'LBL_WORKFLOW_RUNS_WORKFLOW_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'workflowVersion' => array(
            'name' => 'workflowVersion',
            'label' => 'LBL_WORKFLOW_RUNS_WORKFLOW_VERSION',
            'type' => 'int',
            'null' => false,
            'default' => 0,
        ),
        // The Workflowversion the run is pinned to (Workflows D-001); workflowVersion keeps its number.
        'workflowVersionId' => array(
            'name' => 'workflowVersionId',
            'label' => 'LBL_WORKFLOW_RUNS_WORKFLOW_VERSION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true,
        ),
        // The values the run's transform steps computed, as a JSON object of name => value (Workflows D-019): run-wide,
        // a later write of a name winning. Null until a transform step runs.
        'vars' => array(
            'name' => 'vars',
            'label' => 'LBL_WORKFLOW_RUNS_VARS',
            'type' => 'text',
            'null' => true,
        ),
        // The version each workflow the run calls as a sub-process runs, fixed when the run starts: a JSON object of
        // workflowId => {id, number} (Workflows D-011).
        'pins' => array(
            'name' => 'pins',
            'label' => 'LBL_WORKFLOW_RUNS_PINS',
            'type' => 'text',
            'null' => true,
        ),
        // The W3C traceparent of the trigger that started the run (Observability PP-007): every job of the run carries it,
        // so the run joins its trace and logs. Null for runs that started before it was stored.
        'traceparent' => array(
            'name' => 'traceparent',
            'label' => 'LBL_WORKFLOW_RUNS_TRACEPARENT',
            'type' => 'varchar',
            'length' => '55',
            'null' => true,
        ),
        'triggerNodeId' => array(
            'name' => 'triggerNodeId',
            'label' => 'LBL_WORKFLOW_RUNS_TRIGGER_NODE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'eventName' => array(
            'name' => 'eventName',
            'label' => 'LBL_WORKFLOW_RUNS_EVENT_NAME',
            'type' => 'varchar',
            'length' => '50',
            'null' => true,
        ),
        'eventId' => array(
            'name' => 'eventId',
            'label' => 'LBL_WORKFLOW_RUNS_EVENT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'entityType' => array(
            'name' => 'entityType',
            'label' => 'LBL_WORKFLOW_RUNS_ENTITY_TYPE',
            'type' => 'varchar',
            'length' => '50',
            'null' => true,
        ),
        'entityId' => array(
            'name' => 'entityId',
            'label' => 'LBL_WORKFLOW_RUNS_ENTITY_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_WORKFLOW_RUNS_PROJECT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        // The user the run's steps act as when it is not the workflow's owner: the connection's service user for a run
        // an inbound webhook started (Workflows D-016). Null for every other run.
        'actingUserId' => array(
            'name' => 'actingUserId',
            'label' => 'LBL_WORKFLOW_RUNS_ACTING_USER_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        // The run this one replays with the same input (Workflows D-020); null for every other run.
        'replayOfRunId' => array(
            'name' => 'replayOfRunId',
            'label' => 'LBL_WORKFLOW_RUNS_REPLAY_OF_RUN_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'parentRunId' => array(
            'name' => 'parentRunId',
            'label' => 'LBL_WORKFLOW_RUNS_PARENT_RUN_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        // The root run of the chain the run belongs to; a run no other run caused is its own root (Workflows D-003).
        'chain' => array(
            'name' => 'chain',
            'label' => 'LBL_WORKFLOW_RUNS_CHAIN',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
        ),
        'depth' => array(
            'name' => 'depth',
            'label' => 'LBL_WORKFLOW_RUNS_DEPTH',
            'type' => 'int',
            'null' => false,
            'default' => 0,
        ),
        // The highest step sequence handed out to the run's step jobs, across all its tokens; allocated under the
        // run's row lock, so the step key (runId, sequence) stays unique while tokens take steps side by side.
        // Nullable as added to a populated table; RunSequence reads a null as 0.
        'lastSequence' => array(
            'name' => 'lastSequence',
            'label' => 'LBL_WORKFLOW_RUNS_LAST_SEQUENCE',
            'type' => 'int',
            'null' => true,
            'default' => 0,
        ),
        'status' => array(
            'name' => 'status',
            'label' => 'LBL_WORKFLOW_RUNS_STATUS',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'inputs' => array(
            'name' => 'inputs',
            'label' => 'LBL_WORKFLOW_RUNS_INPUTS',
            'type' => 'text',
            'null' => true,
        ),
        'error' => array(
            'name' => 'error',
            'label' => 'LBL_WORKFLOW_RUNS_ERROR',
            'type' => 'text',
            'null' => true,
        ),
        'startedAt' => array(
            'name' => 'startedAt',
            'label' => 'LBL_WORKFLOW_RUNS_STARTED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'finishedAt' => array(
            'name' => 'finishedAt',
            'label' => 'LBL_WORKFLOW_RUNS_FINISHED_AT',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateCreated' => array(
            'name' => 'dateCreated',
            'label' => 'LBL_WORKFLOW_RUNS_DATE_CREATED',
            'type' => 'datetime',
            'null' => true,
        ),
        'dateModified' => array(
            'name' => 'dateModified',
            'label' => 'LBL_WORKFLOW_RUNS_DATE_MODIFIED',
            'type' => 'datetime',
            'null' => true,
        ),
        'deleted' => array(
            'name' => 'deleted',
            'label' => 'LBL_WORKFLOW_RUNS_DELETED',
            'type' => 'bool',
            'length' => '1',
            'null' => false,
            'default' => 0,
            'acl' => false,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
        'workflowId' => 'index',
        // The workflow budget's question: how many runs did the workflow start in the last hour (Limits D-003).
        'workflowIdDateCreated' => array('type' => 'index', 'columns' => array('workflowId', 'dateCreated')),
        'projectId' => 'index',
        'entityId' => 'index',
        'parentRunId' => 'index',
        'replayOfRunId' => 'index',
        'chainDateCreated' => array('type' => 'index', 'columns' => array('chain', 'dateCreated')),
        'status' => 'index',
        // The retention cleanup's question: which finished runs are older than their period (Runtime D-011).
        'finished_finishedAt' => array(
            'type' => 'index',
            'columns' => array('status', 'finishedAt'),
            'where' => 'status IN (\'completed\', \'failed\', \'cancelled\')',
        ),
        // The run attention view's failed question: which live runs are still failed (Workflows D-021).
        'failed_finishedAt' => array(
            'type' => 'index',
            'columns' => array('finishedAt'),
            'where' => 'status = \'failed\' AND deleted = false',
        ),
        // An event starts a workflow at a trigger node once (Runtime D-005); runs without an eventId stay apart.
        'workflowId_eventId_triggerNodeId' => array(
            'type' => 'unique',
            'columns' => array('workflowId', 'eventId', 'triggerNodeId'),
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
            'pinnedVersion' => array(
                'primaryKey' => 'workflowVersionId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowversion',
                'relatedKey' => 'id'
            ),
            'project' => array(
                'primaryKey' => 'projectId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Project',
                'relatedKey' => 'id'
            ),
            'parentRun' => array(
                'primaryKey' => 'parentRunId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowrun',
                'relatedKey' => 'id'
            ),
            'replayOf' => array(
                'primaryKey' => 'replayOfRunId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowrun',
                'relatedKey' => 'id'
            ),
        ),
        'hasMany' => array(
            'steps' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowrunstep',
                'relatedKey' => 'runId'
            ),
            'tokens' => array(
                'primaryKey' => 'id',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Runtoken',
                'relatedKey' => 'runId'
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
    ],
);

return $models;
