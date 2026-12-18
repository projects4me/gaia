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
 * - workers: live workers of the lane (running and seen within the heartbeat deadline, as Runtimeoverdue reads it).
 * - capacitySecondsPerHour: worker seconds an hour the lane can give: the latest done Capacitycalibration's
 *   workerSecondsPerHour of the lane, else (none, or 0) live workers x 3600 (Runtime D-016). A calibration is a snapshot: after the
 *   worker count changes the capacity (and so the percent) stays at the calibrated figure until the next calibration.
 *   Attempts are counted in full by their start time, so this differs from the log based p4m_jobs_worker_seconds:sum1h.
 * - usedSecondsLastHour: worker seconds the lane's job attempts started in the last hour took (durationMs).
 * - utilisationPercent: used over capacity in whole percent, 0 when the lane has no capacity; may pass 100.
 *
 * The counts read only queued, leased and dead rows (the partial indexes can serve them), never the finished history;
 * deadJobs is cumulative, so it depends on the retention pruning of dead jobs. The lane list below mirrors
 * `runtime.lanes` (config/runtime.php): change both together, RuntimeLaneViewTest fails when they differ. Times are UTC. Read-only resource, as
 * Runtimeoverdue (Clock D-004): list and get for the observability service only; users have no access.
 */
$models['Runtimelane'] = array(
    'tableName' => 'runtime_lane',
    'viewSql' => <<<'SQL'
SELECT r.id, r."readyJobs", r."heldJobs", r."leasedJobs", r."lagSeconds", r."deadRecentJobs", r."deadJobs", r.workers,
    r."capacitySecondsPerHour", r."usedSecondsLastHour",
    CASE WHEN r."capacitySecondsPerHour" = 0 THEN 0
        ELSE round(100.0 * r."usedSecondsLastHour" / r."capacitySecondsPerHour")::int END AS "utilisationPercent"
FROM (
SELECT l.lane::varchar AS id,
    COALESCE(q."readyJobs", 0)::int AS "readyJobs",
    COALESCE(q."heldJobs", 0)::int AS "heldJobs",
    COALESCE(q."leasedJobs", 0)::int AS "leasedJobs",
    COALESCE(q."lagSeconds", 0)::int AS "lagSeconds",
    COALESCE(d."deadRecentJobs", 0)::int AS "deadRecentJobs",
    COALESCE(d."deadJobs", 0)::int AS "deadJobs",
    COALESCE(w.workers, 0)::int AS "workers",
    COALESCE(NULLIF(c."calibratedSeconds", 0), COALESCE(w.workers, 0) * 3600)::int AS "capacitySecondsPerHour",
    COALESCE(u."usedSeconds", 0)::int AS "usedSecondsLastHour"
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
LEFT JOIN (
    SELECT lane.lane, count(*) AS workers
    FROM workers wk
    CROSS JOIN LATERAL unnest(string_to_array(replace(wk.lanes, ' ', ''), ',')) AS lane(lane)
    WHERE wk."stoppedAt" IS NULL
        AND wk."lastSeenAt" >= (now() AT TIME ZONE 'UTC') - make_interval(secs => {{heartbeatDeadlineSeconds}})
    GROUP BY lane.lane
) w ON w.lane = l.lane
LEFT JOIN (
    SELECT lanes.key AS lane, (lanes.value ->> 'workerSecondsPerHour')::numeric AS "calibratedSeconds"
    FROM (
        SELECT cc.result::json AS result
        FROM capacity_calibrations cc
        WHERE cc.status = 'done' AND cc.deleted = false AND cc.result IS NOT NULL
        ORDER BY cc."dateCreated" DESC
        LIMIT 1
    ) latest
    CROSS JOIN LATERAL json_each(latest.result -> 'lanes') AS lanes(key, value)
) c ON c.lane = l.lane
LEFT JOIN (
    SELECT j.lane, sum(a."durationMs") / 1000.0 AS "usedSeconds"
    FROM job_attempts a
    JOIN jobs j ON j.id = a."jobId"
    WHERE a."startedAt" >= (now() AT TIME ZONE 'UTC') - interval '1 hour'
    GROUP BY j.lane
) u ON u.lane = l.lane
) r
SQL
    ,
    'viewSettings' => '\\Gaia\\Libraries\\Clock\\OverdueViewSettings',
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
        'workers' => array(
            'name' => 'workers',
            'label' => 'LBL_RUNTIME_LANE_WORKERS',
            'type' => 'int',
            'length' => '11',
            'null' => false,
        ),
        'capacitySecondsPerHour' => array(
            'name' => 'capacitySecondsPerHour',
            'label' => 'LBL_RUNTIME_LANE_CAPACITY_SECONDS_PER_HOUR',
            'type' => 'int',
            'length' => '11',
            'null' => false,
        ),
        'usedSecondsLastHour' => array(
            'name' => 'usedSecondsLastHour',
            'label' => 'LBL_RUNTIME_LANE_USED_SECONDS_LAST_HOUR',
            'type' => 'int',
            'length' => '11',
            'null' => false,
        ),
        'utilisationPercent' => array(
            'name' => 'utilisationPercent',
            'label' => 'LBL_RUNTIME_LANE_UTILISATION_PERCENT',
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
