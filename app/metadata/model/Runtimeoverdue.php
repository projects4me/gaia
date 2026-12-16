<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/*
 * The runtime's overdue expectations (Clock D-003, PP-005): every time-based promise the runtime makes, checked from
 * the row that holds it, so a promise costs no extra write, cannot exist without its check and needs no cleanup. One
 * row per promise that is late now:
 *
 * - schedule.fire (Schedule): an active schedule whose nextDueAt plus the schedule grace has passed, or that has no
 *   live schedule.fire job for its nextDueAt (or no nextDueAt at all). expectedBy is nextDueAt plus the grace when that
 *   has passed, else the schedule's dateModified (its fire job should have been there since its last change).
 * - timer.fire (Job): a queued job whose expectBy has passed (an expected timer, NewJob option `expected`). Once
 *   claimed it has run; a stuck run is a job.lease, and a failed attempt clears expectBy. A job with a held
 *   concurrency key (runtime_keys, Runtime D-013) waits on purpose and is not reported.
 * - job.lease (Job): a leased job whose leaseExpiresAt plus the lease grace has passed (the lease reaper is behind).
 * - clock.tick (Clocktick): a clock subscriber whose last tick is older than 3 times its tick interval (a fixed
 *   factor: three missed ticks, whatever the interval).
 * - worker.heartbeat (Worker): a worker not stopped whose lastSeenAt is older than the heartbeat deadline.
 *
 * - id: a uuid derived from kind and subjectId (md5 of "<kind>:<subjectId>"), stable across reads.
 * - workspaceId: the schedule's workspace; a job's through its run (the run's workflow, else its project); empty
 *   otherwise.
 * - detail: what the subject is: the schedule's name, the job's kind, the clock subscriber, the worker's host:pid.
 *
 * Graces come from configuration (`runtime.overdue`, `runtime.heartbeatDeadlineSeconds`; PP-013), filled in by
 * OverdueViewSettings at every migrate. Each branch reads live rows only through a partial index (schedules
 * active_nextDueAt, jobs live_expectBy, leased_leaseExpiresAt and live_idempotencyKey, workers running), so the view
 * never scans history; clock_state holds one row per subscriber. Times are UTC. Read-only resource (Clock D-004): list and get
 * for the observability service only; users have no access yet.
 */
$models['Runtimeoverdue'] = array(
    'tableName' => 'runtime_overdue',
    'viewSql' => <<<'SQL'
SELECT md5(overdue.kind || ':' || overdue."subjectId")::uuid::varchar AS id, overdue.*
FROM (
    SELECT 'schedule.fire'::varchar AS kind,
        'Schedule'::varchar AS "subjectType",
        s.id::varchar AS "subjectId",
        NULLIF(s."workspaceId", '')::varchar AS "workspaceId",
        CASE WHEN s."nextDueAt" < (now() AT TIME ZONE 'UTC') - make_interval(secs => {{scheduleGraceSeconds}})
            THEN s."nextDueAt" + make_interval(secs => {{scheduleGraceSeconds}})
            ELSE s."dateModified" END AS "expectedBy",
        s.name::varchar AS detail
    FROM schedules s
    WHERE s.status = 'active'
        AND (s."nextDueAt" IS NULL
            OR s."nextDueAt" < (now() AT TIME ZONE 'UTC') - make_interval(secs => {{scheduleGraceSeconds}})
            OR NOT EXISTS (SELECT 1 FROM jobs fire
                WHERE fire."idempotencyKey" = 'schedule:' || s.id || ':'
                    || to_char(s."nextDueAt", 'YYYY-MM-DD"T"HH24:MI:SS"Z"')
                    AND fire.status IN ('queued', 'leased')))
    UNION ALL
    SELECT 'timer.fire'::varchar, 'Job'::varchar, j.id::varchar,
        COALESCE(NULLIF(w."workspaceId", ''), NULLIF(p."workspaceId", ''))::varchar,
        j."expectBy",
        j.kind::varchar
    FROM jobs j
    LEFT JOIN workflow_runs r ON r.id = j."runId"
    LEFT JOIN workflows w ON w.id = r."workflowId"
    LEFT JOIN projects p ON p.id = r."projectId"
    WHERE j."expectBy" < (now() AT TIME ZONE 'UTC')
        AND j.status = 'queued'
        AND NOT EXISTS (SELECT 1 FROM runtime_keys k
            WHERE k."key" IN (j."concurrencyKey", j."groupKey") AND k."heldUntil" > (now() AT TIME ZONE 'UTC'))
    UNION ALL
    SELECT 'job.lease'::varchar, 'Job'::varchar, j.id::varchar,
        COALESCE(NULLIF(w."workspaceId", ''), NULLIF(p."workspaceId", ''))::varchar,
        j."leaseExpiresAt" + make_interval(secs => {{leaseGraceSeconds}}),
        j.kind::varchar
    FROM jobs j
    LEFT JOIN workflow_runs r ON r.id = j."runId"
    LEFT JOIN workflows w ON w.id = r."workflowId"
    LEFT JOIN projects p ON p.id = r."projectId"
    WHERE j.status = 'leased'
        AND j."leaseExpiresAt" < (now() AT TIME ZONE 'UTC') - make_interval(secs => {{leaseGraceSeconds}})
    UNION ALL
    SELECT 'clock.tick'::varchar, 'Clocktick'::varchar, c.id::varchar, NULL::varchar,
        c."lastTickAt" + make_interval(secs => 3 * c."intervalSeconds"),
        c.subscriber::varchar
    FROM clock_state c
    WHERE NOT c.deleted
        AND c."lastTickAt" < (now() AT TIME ZONE 'UTC') - make_interval(secs => 3 * c."intervalSeconds")
    UNION ALL
    SELECT 'worker.heartbeat'::varchar, 'Worker'::varchar, wk.id::varchar, NULL::varchar,
        wk."lastSeenAt" + make_interval(secs => {{heartbeatDeadlineSeconds}}),
        (wk.host || ':' || wk.pid)::varchar
    FROM workers wk
    WHERE wk."stoppedAt" IS NULL
        AND wk."lastSeenAt" < (now() AT TIME ZONE 'UTC') - make_interval(secs => {{heartbeatDeadlineSeconds}})
) AS overdue
SQL
    ,
    'viewSettings' => '\\Gaia\\Libraries\\Clock\\OverdueViewSettings',
    'isView' => true,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_RUNTIME_OVERDUE_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
            'identifier' => true
        ),
        'kind' => array(
            'name' => 'kind',
            'label' => 'LBL_RUNTIME_OVERDUE_KIND',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'subjectType' => array(
            'name' => 'subjectType',
            'label' => 'LBL_RUNTIME_OVERDUE_SUBJECT_TYPE',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
        ),
        'subjectId' => array(
            'name' => 'subjectId',
            'label' => 'LBL_RUNTIME_OVERDUE_SUBJECT_ID',
            'type' => 'varchar',
            'length' => '36',
            'null' => false,
        ),
        'workspaceId' => array(
            'name' => 'workspaceId',
            'label' => 'LBL_RUNTIME_OVERDUE_WORKSPACE',
            'type' => 'varchar',
            'length' => '36',
            'null' => true,
            'relatedIdentifier' => true
        ),
        'expectedBy' => array(
            'name' => 'expectedBy',
            'label' => 'LBL_RUNTIME_OVERDUE_EXPECTED_BY',
            'type' => 'datetime',
            'null' => true,
        ),
        'detail' => array(
            'name' => 'detail',
            'label' => 'LBL_RUNTIME_OVERDUE_DETAIL',
            'type' => 'varchar',
            'length' => '255',
            'null' => true,
        ),
    ),
    'indexes' => array(
        'id' => 'primary',
    ),
    'foriegnKeys' => array(),
    'triggers' => array(),
    'functions' => array(),
    'relationships' => array(),
    'behaviors' => array(),
    'acl' => [
        'users' => false,
        'service' => [
            'actions' => ['get'],
            'kinds' => ['observability'],
        ],
    ],
);

return $models;
