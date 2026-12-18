<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/*
 * The workflow runs that need someone's attention (Workflows D-021): one row per run that failed and was not dealt
 * with, or that waits past a deadline. Read-only (database view run_attention).
 *
 * - failed: a run whose status is still failed (a retry puts it back to running, RunRetry) and that no run replays
 *   (no live run has it as replayOfRunId, Workflows D-020). since is when it finished; deadline is empty. Runs leave
 *   with the run retention (Runtime D-011), so the list never reaches further back.
 * - overdue: a waiting run with a queued expected timer job (a wait step's timer or a 'Run agent' step's claim or
 *   finish deadline, Clock D-006) whose expectBy has passed, the same promise the overdue view reports as
 *   timer.fire (Clock D-003). deadline is the timer's dueAt (the "Waiting until" of the run's step); since is its
 *   expectBy, the deadline plus the timer grace. A run with several late timers has one row, for the earliest.
 *
 * - id: a uuid derived from reason and runId (md5 of "<reason>:<runId>"), stable across reads.
 * - workspaceId: the run's workflow's workspace, else its project's; empty otherwise.
 * - A run of a deleted workflow or project is not listed (projects.deleted may be smallint, so both compare as int).
 *
 * Each branch reads live rows through a partial index (workflow_runs failed_finishedAt, jobs live_expectBy), so the
 * view never scans the run history. Times are UTC. Reading needs runattention.get and, as an authorization group,
 * project.get; a members scope keeps the caller to the runs of their projects (RBAC D-028).
 */
$models['Runattention'] = array(
    'tableName' => 'run_attention',
    'viewSql' => <<<'SQL'
SELECT md5(attention.reason || ':' || attention."runId")::uuid::varchar AS id, attention.*
FROM (
    SELECT r.id::varchar AS "runId",
        r."workflowId"::varchar AS "workflowId",
        NULLIF(r."projectId", '')::varchar AS "projectId",
        COALESCE(NULLIF(w."workspaceId", ''), NULLIF(p."workspaceId", ''))::varchar AS "workspaceId",
        'failed'::varchar AS reason,
        COALESCE(r."finishedAt", r."dateModified") AS since,
        NULL::timestamp AS deadline
    FROM workflow_runs r
    LEFT JOIN workflows w ON w.id = r."workflowId"
    LEFT JOIN projects p ON p.id = r."projectId"
    WHERE r.status = 'failed'
        AND r.deleted = false
        AND COALESCE(w.deleted::int, 0) = 0
        AND COALESCE(p.deleted::int, 0) = 0
        AND NOT EXISTS (SELECT 1 FROM workflow_runs replay
            WHERE replay."replayOfRunId" = r.id AND replay.deleted = false)
    UNION ALL
    SELECT late."runId", late."workflowId", late."projectId", late."workspaceId", late.reason, late.since,
        late.deadline
    FROM (
        SELECT DISTINCT ON (r.id) r.id::varchar AS "runId",
            r."workflowId"::varchar AS "workflowId",
            NULLIF(r."projectId", '')::varchar AS "projectId",
            COALESCE(NULLIF(w."workspaceId", ''), NULLIF(p."workspaceId", ''))::varchar AS "workspaceId",
            'overdue'::varchar AS reason,
            j."expectBy" AS since,
            j."dueAt" AS deadline
        FROM jobs j
        INNER JOIN workflow_runs r ON r.id = j."runId"
        LEFT JOIN workflows w ON w.id = r."workflowId"
        LEFT JOIN projects p ON p.id = r."projectId"
        WHERE j."expectBy" < (now() AT TIME ZONE 'UTC')
            AND j.status = 'queued'
            AND r.status = 'waiting'
            AND r.deleted = false
            AND COALESCE(w.deleted::int, 0) = 0
            AND COALESCE(p.deleted::int, 0) = 0
        ORDER BY r.id, j."expectBy", j.id
    ) AS late
) AS attention
SQL
    ,
    'isView' => true,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_RUN_ATTENTION_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'runId' => array(
            'name' => 'runId',
            'label' => 'LBL_RUN_ATTENTION_RUN',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'relatedIdentifier' => true
        ),
        'workflowId' => array(
            'name' => 'workflowId',
            'label' => 'LBL_RUN_ATTENTION_WORKFLOW',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'projectId' => array(
            'name' => 'projectId',
            'label' => 'LBL_RUN_ATTENTION_PROJECT',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_RUN_ATTENTION_WORKSPACE',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'reason' => array(
            'name' => 'reason',
            'label' => 'LBL_RUN_ATTENTION_REASON',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'since' => array(
            'name' => 'since',
            'label' => 'LBL_RUN_ATTENTION_SINCE',
            'type' => 'datetime',
            'null' => true,
        ),
        'deadline' => array(
            'name' => 'deadline',
            'label' => 'LBL_RUN_ATTENTION_DEADLINE',
            'type' => 'datetime',
            'null' => true,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(
        'hasOne' => array(
            'run' => array(
                'primaryKey' => 'runId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflowrun',
                'relatedKey' => 'id',
            ),
            'workflow' => array(
                'primaryKey' => 'workflowId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workflow',
                'relatedKey' => 'id',
            ),
            'project' => array(
                'primaryKey' => 'projectId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Project',
                'relatedKey' => 'id',
            ),
            'workspace' => array(
                'primaryKey' => 'workspaceId',
                'relatedModel' => '\\Gaia\\MVC\\Models\\Workspace',
                'relatedKey' => 'id',
            ),
        ),
    ),
    'behaviors' => array(),
    'acl' => [
        'groups' => ['Project'],
    ],
);

return $models;
