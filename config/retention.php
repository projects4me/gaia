<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * Retention (PP-007, Runtime D-008): how long the runtime's history is kept before the daily `retention.cleanup` job
 * deletes it for good.
 *
 * - batchSize: the most rows one delete statement removes; a target is cleaned batch by batch until a batch comes back
 *   short.
 * - timeBudgetSeconds: how long one cleanup may run; when it is spent, the remaining batches wait for the next day.
 * - periods: how many days each target keeps its rows, by target name. jobsSucceeded, jobsCancelled and jobsDead are
 *   finished jobs by status (counted from finishedAt; their attempts go with them), outboxDispatched the outbox rows
 *   already dispatched (from dispatchedAt), workersStopped the worker rows whose last report (the heartbeat, or the
 *   stop) is older. workflowRuns the finished runs (from finishedAt; their steps, tokens and actor steps go with
 *   them), deliveriesSucceeded and deliveriesFailed the integration deliveries by outcome (from createdAt),
 *   webhookInbox the inbox rows already handled (from receivedAt) and connectionTests the connection tests (from
 *   dateCreated). eventRates the hourly event and webhook counts (from hourStart), capacityEstimates the capacity
 *   estimates (from dateCreated).
 */
$retentionDays = function ($name, $default) {
    $value = filter_var(getenv($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    return $value === false ? $default : $value;
};

$config['retention'] = array(
    'batchSize' => $retentionDays('RETENTION_BATCH_SIZE', 1000),
    'timeBudgetSeconds' => $retentionDays('RETENTION_TIME_BUDGET_SECONDS', 120),
    'periods' => array(
        'jobsSucceeded' => $retentionDays('RETENTION_JOBS_SUCCEEDED_DAYS', 7),
        'jobsCancelled' => $retentionDays('RETENTION_JOBS_CANCELLED_DAYS', 7),
        'jobsDead' => $retentionDays('RETENTION_JOBS_DEAD_DAYS', 30),
        'outboxDispatched' => $retentionDays('RETENTION_OUTBOX_DISPATCHED_DAYS', 7),
        'workersStopped' => $retentionDays('RETENTION_WORKERS_STOPPED_DAYS', 7),
        'workflowRuns' => $retentionDays('RETENTION_WORKFLOW_RUNS_DAYS', 90),
        'deliveriesSucceeded' => $retentionDays('RETENTION_DELIVERIES_SUCCEEDED_DAYS', 14),
        'deliveriesFailed' => $retentionDays('RETENTION_DELIVERIES_FAILED_DAYS', 30),
        'webhookInbox' => $retentionDays('RETENTION_WEBHOOK_INBOX_DAYS', 14),
        'connectionTests' => $retentionDays('RETENTION_CONNECTION_TESTS_DAYS', 30),
        'eventRates' => $retentionDays('RETENTION_EVENT_RATES_DAYS', 90),
        'capacityEstimates' => $retentionDays('RETENTION_CAPACITY_ESTIMATES_DAYS', 30),
        'rateBuckets' => $retentionDays('RETENTION_RATE_BUCKETS_DAYS', 1),
    ),
);

return $config;
