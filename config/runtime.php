<?php

/**
 * Durable runtime: the job queue's limits (Runtime D-001; all limits are configuration, PP-013).
 *
 * - lanes: the worker pools a job can be queued on.
 * - reservedLanes: lane names kept for later (interactive calls, PP-006); nothing can be queued on them yet.
 * - leaseSeconds: how long a claim holds a job before it must renew the lease.
 * - batchSize: how many jobs one claim takes at most.
 * - concurrencyCaps: how many leased jobs a concurrency key may have at once, by key prefix (the longest matching
 *   prefix wins), as JSON, e.g. {"connection:": 2, "entity:": 1}.
 * - defaultConcurrencyCap: the cap of a key no prefix matches.
 * - timeBudgets: how long a job of a kind may run, in seconds, by kind, as JSON, e.g. {"integration.poll": 120}.
 * - defaultTimeBudgetSeconds: the budget of a kind not listed.
 */
$runtimePositiveInt = function ($name, $default) {
    $value = filter_var(getenv($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    return $value === false ? $default : $value;
};

$runtimeJsonMap = function ($name) {
    $value = json_decode((string) getenv($name), true);

    return is_array($value) ? $value : [];
};

$config['runtime'] = array(
    'lanes' => array('dispatcher', 'internal', 'external', 'agent', 'bulk'),
    'reservedLanes' => array('interactive'),
    'leaseSeconds' => $runtimePositiveInt('RUNTIME_LEASE_SECONDS', 60),
    'batchSize' => $runtimePositiveInt('RUNTIME_BATCH_SIZE', 10),
    'concurrencyCaps' => $runtimeJsonMap('RUNTIME_CONCURRENCY_CAPS'),
    'defaultConcurrencyCap' => $runtimePositiveInt('RUNTIME_DEFAULT_CONCURRENCY_CAP', 1),
    'timeBudgets' => $runtimeJsonMap('RUNTIME_TIME_BUDGETS'),
    'defaultTimeBudgetSeconds' => $runtimePositiveInt('RUNTIME_DEFAULT_TIME_BUDGET_SECONDS', 60),
);

return $config;
