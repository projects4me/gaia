<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/*
 * The state of each runtime lane (Process Platform observability 4.1 and 6, PP-007): queue depth, queue lag and dead
 * jobs, which are state and so cannot come from log lines. One row per lane of `runtime.lanes` (listed in the view,
 * so a lane with no jobs still reports zeros), even for the lanes reserved for later:
 *
 * - id: the lane name.
 * - readyJobs: queued jobs that are due now (dueAt not in the future) and have no held key; the claim index (partial,
 *   queued) serves it.
 * - heldJobs: queued jobs that are due now but wait on purpose: a concurrency key of theirs (concurrencyKey or
 *   groupKey) is held in runtime_keys (Runtime D-013). They are not ready, and their wait is not lag.
 * - leasedJobs: jobs leased now, through the partial leased_leaseExpiresAt index.
 * - lagSeconds: now minus the oldest dueAt of a ready job (held jobs left out), in whole seconds; 0 when no job is
 *   ready.
 * - deadRecentJobs: jobs that died in the last 15 minutes (finishedAt), through the partial dead_lane_finishedAt index.
 * - deadJobs: all dead jobs of the lane, through the same index.
 *
 * The counts read only queued, leased and dead rows (the partial indexes can serve them), never the finished history;
 * deadJobs is cumulative, so it depends on the retention pruning of dead jobs. The lane list below mirrors
 * `runtime.lanes` (config/runtime.php): change both together, RuntimeLaneViewTest fails when they differ. Times are UTC. Read-only resource, as
 * Runtimeoverdue (Clock D-004): list and get for the observability service only; users have no access.
 */
$models['Runtimelane'] = array(
    'tableName' => 'runtime_lane',
    'viewSql' => <<<'SQL'
SELECT l.lane::varchar AS id,
    COALESCE(q."readyJobs", 0)::int AS "readyJobs",
    COALESCE(q."heldJobs", 0)::int AS "heldJobs",
    COALESCE(q."leasedJobs", 0)::int AS "leasedJobs",
    COALESCE(q."lagSeconds", 0)::int AS "lagSeconds",
    COALESCE(d."deadRecentJobs", 0)::int AS "deadRecentJobs",
    COALESCE(d."deadJobs", 0)::int AS "deadJobs"
FROM (VALUES ('dispatcher'), ('internal'), ('external'), ('agent'), ('bulk')) AS l(lane)
LEFT JOIN (
    SELECT j.lane,
        count(*) FILTER (WHERE j.status = 'queued' AND j."dueAt" <= (now() AT TIME ZONE 'UTC')
            AND h.held IS NULL) AS "readyJobs",
        count(*) FILTER (WHERE j.status = 'queued' AND j."dueAt" <= (now() AT TIME ZONE 'UTC')
            AND h.held) AS "heldJobs",
        count(*) FILTER (WHERE j.status = 'leased') AS "leasedJobs",
        floor(extract(epoch FROM (now() AT TIME ZONE 'UTC') - min(j."dueAt")
            FILTER (WHERE j.status = 'queued' AND j."dueAt" <= (now() AT TIME ZONE 'UTC')
                AND h.held IS NULL)))::int AS "lagSeconds"
    FROM jobs j
    LEFT JOIN LATERAL (
        SELECT true AS held FROM runtime_keys k
        WHERE j.status = 'queued' AND k."key" IN (j."concurrencyKey", j."groupKey")
            AND k."heldUntil" > (now() AT TIME ZONE 'UTC')
        LIMIT 1
    ) h ON true
    WHERE j.status IN ('queued', 'leased')
    GROUP BY j.lane
) q ON q.lane = l.lane
LEFT JOIN (
    SELECT j.lane,
        count(*) FILTER (WHERE j."finishedAt" >= (now() AT TIME ZONE 'UTC') - interval '15 minutes') AS "deadRecentJobs",
        count(*) AS "deadJobs"
    FROM jobs j
    WHERE j.status = 'dead'
    GROUP BY j.lane
) d ON d.lane = l.lane
SQL
    ,
    'isView' => true,
    'fields' => array(
        'id' => array(
            'name' => 'id',
            'label' => 'LBL_RUNTIME_LANE_ID',
            'type' => 'varchar',
            'length' => '20',
            'null' => false,
            'identifier' => true
        ),
        'readyJobs' => array(
            'name' => 'readyJobs',
            'label' => 'LBL_RUNTIME_LANE_READY_JOBS',
            'type' => 'int',
            'length' => '11',
            'null' => false,
        ),
        'heldJobs' => array(
            'name' => 'heldJobs',
            'label' => 'LBL_RUNTIME_LANE_HELD_JOBS',
            'type' => 'int',
            'length' => '11',
            'null' => false,
        ),
        'leasedJobs' => array(
            'name' => 'leasedJobs',
            'label' => 'LBL_RUNTIME_LANE_LEASED_JOBS',
            'type' => 'int',
            'length' => '11',
            'null' => false,
        ),
        'lagSeconds' => array(
            'name' => 'lagSeconds',
            'label' => 'LBL_RUNTIME_LANE_LAG_SECONDS',
            'type' => 'int',
            'length' => '11',
            'null' => false,
        ),
        'deadRecentJobs' => array(
            'name' => 'deadRecentJobs',
            'label' => 'LBL_RUNTIME_LANE_DEAD_RECENT_JOBS',
            'type' => 'int',
            'length' => '11',
            'null' => false,
        ),
        'deadJobs' => array(
            'name' => 'deadJobs',
            'label' => 'LBL_RUNTIME_LANE_DEAD_JOBS',
            'type' => 'int',
            'length' => '11',
            'null' => false,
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
