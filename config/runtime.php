<?php

/**
 * Durable runtime: the job queue's limits (Runtime D-001; all limits are configuration, PP-013).
 *
 * - lanes: the worker pools a job can be queued on.
 * - reservedLanes: lane names kept for later (interactive calls, PP-006); nothing can be queued on them yet.
 * - leaseSeconds: how long a claim holds a job before it must renew the lease.
 * - batchSize: how many jobs one claim takes at most.
 * - concurrencyCaps: how many leased jobs a concurrency key may have at once, by key prefix (the longest matching
 *   prefix wins), as JSON, e.g. {"connection:": 2, "entity:": 1}. The jobs of one workflow run share the key
 *   run:<runId> (WorkflowStepQueue) and are capped at 1, so a run's steps and resumes take turns. The connector calls
 *   of one integration connection share connection:<connectionId> (IntegrationExecuteJob, Integrations D-006), capped
 *   by RUNTIME_CONNECTION_CONCURRENCY_CAP (1 by default, the ConnectorLimits default). The environment may set other
 *   prefixes, and overrides run: or connection: only by naming it. A key's own cap in runtime_keys
 *   (JobQueue::setKeyCap, Runtime D-013) beats its prefix's; a job's groupKey is capped the same way.
 * - defaultConcurrencyCap: the cap of a key no prefix matches.
 * - timeBudgets: how long a job of a kind may run, in seconds, by kind, as JSON, e.g. {"integration.poll": 120}.
 * - defaultTimeBudgetSeconds: the budget of a kind not listed.
 * - retry: how a failed job is retried (Runtime D-003): backoff base in seconds, factor and ceiling in seconds (full
 *   jitter), maxAttempts for a job queued without its own, and the window in seconds from the first attempt after
 *   which a job is dead. byKind overrides any of them for a kind, as JSON, e.g.
 *   {"integration.poll": {"maxAttempts": 3}}. limits are the most a workflow step may set its own retry policy to
 *   (maxAttempts 20, backoff base 3600 s, backoff ceiling 86400 s; Reliability §3): a node's `retry` config above
 *   them is refused at publish. These are passed through unchecked: RetrySettings validates them and
 *   owns their defaults (2, 2, 900, 8, 86400).
 * - shutdownGraceSeconds: how long a worker told to stop (SIGTERM) lets its current job finish before it gives the
 *   job back to the queue (Runtime D-004).
 * - workerConnections: how many database connections one worker process may open (at least 2: a control connection
 *   and the handler's). Workers are their own processes, so they never share the web tier's connections.
 * - heartbeatIntervalSeconds: the most often a worker writes its heartbeat (workers.lastSeenAt), whatever the tick rate
 *   (Runtime D-010).
 * - heartbeatDeadlineSeconds: how long a worker may go without a heartbeat before the overdue view counts it as silent.
 * - overdue (Clock D-003): the graces of the overdue view (runtime_overdue), in seconds. timerGraceSeconds is added
 *   to an expected timer's dueAt to set its expectBy; scheduleGraceSeconds is how late an active schedule's nextDueAt
 *   may be; leaseGraceSeconds is how long an expired lease may stay unreclaimed. The view is rebuilt with these values
 *   at every migrate, so a change to schedule, lease or heartbeat graces takes effect at the next migrate.
 * - timers (Clock D-007): maxDays is the longest a workflow's delay step may wait; a longer duration is refused.
 * - loops (Workflows D-012): maxItems is the most items one loop step may run (at most 10000; more fails the step
 *   before any child run starts); maxParallel is the most child runs a parallel loop keeps in flight.
 * - schedules (Clock D-002): misfirePolicy is the policy of a schedule defined without one (fire_once, fire_all or skip;
 *   fire_once when unknown); fireAllMax is the most missed slots one fire of a fire_all schedule runs, the rest stay
 *   due.
 * - metricsStoreUrl: the metrics store's base URL (e.g. http://metrics-store.observability.svc.cluster.local), where
 *   workers read the web p95 for backpressure (Reliability §4.3). Empty turns that signal off: workers never throttle on
 *   web latency.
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
    // The runtime_lane view (app/metadata/model/Runtimelane.php) lists these lanes in its SQL: change both together.
    'lanes' => array('dispatcher', 'internal', 'external', 'agent', 'bulk'),
    'reservedLanes' => array('interactive'),
    'leaseSeconds' => $runtimePositiveInt('RUNTIME_LEASE_SECONDS', 60),
    'batchSize' => $runtimePositiveInt('RUNTIME_BATCH_SIZE', 10),
    'concurrencyCaps' => array_merge(
        array(
            'run:' => 1,
            'connection:' => $runtimePositiveInt('RUNTIME_CONNECTION_CONCURRENCY_CAP', 1),
        ),
        $runtimeJsonMap('RUNTIME_CONCURRENCY_CAPS')
    ),
    'defaultConcurrencyCap' => $runtimePositiveInt('RUNTIME_DEFAULT_CONCURRENCY_CAP', 1),
    // retention.cleanup keeps a minute over its own budget (config/retention.php), so it stops before the alarm.
    'timeBudgets' => array_merge(
        array('retention.cleanup' => $runtimePositiveInt('RETENTION_TIME_BUDGET_SECONDS', 120) + 60),
        $runtimeJsonMap('RUNTIME_TIME_BUDGETS')
    ),
    'defaultTimeBudgetSeconds' => $runtimePositiveInt('RUNTIME_DEFAULT_TIME_BUDGET_SECONDS', 60),
    'shutdownGraceSeconds' => $runtimePositiveInt('RUNTIME_SHUTDOWN_GRACE_SECONDS', 25),
    'workerConnections' => $runtimePositiveInt('RUNTIME_WORKER_CONNECTIONS', 2),
    'heartbeatIntervalSeconds' => $runtimePositiveInt('RUNTIME_HEARTBEAT_INTERVAL_SECONDS', 30),
    'heartbeatDeadlineSeconds' => $runtimePositiveInt('RUNTIME_HEARTBEAT_DEADLINE_SECONDS', 120),
    'overdue' => array(
        'timerGraceSeconds' => $runtimePositiveInt('RUNTIME_OVERDUE_TIMER_GRACE_SECONDS', 60),
        'scheduleGraceSeconds' => $runtimePositiveInt('RUNTIME_OVERDUE_SCHEDULE_GRACE_SECONDS', 60),
        'leaseGraceSeconds' => $runtimePositiveInt('RUNTIME_OVERDUE_LEASE_GRACE_SECONDS', 60),
    ),
    'timers' => array(
        'maxDays' => $runtimePositiveInt('RUNTIME_TIMER_MAX_DAYS', 365),
    ),
    'loops' => array(
        'maxItems' => $runtimePositiveInt('RUNTIME_LOOP_MAX_ITEMS', 1000),
        'maxParallel' => $runtimePositiveInt('RUNTIME_LOOP_MAX_PARALLEL', 10),
    ),
    'schedules' => array(
        'misfirePolicy' => getenv('RUNTIME_SCHEDULE_MISFIRE_POLICY') ?: 'fire_once',
        'fireAllMax' => $runtimePositiveInt('RUNTIME_SCHEDULE_FIRE_ALL_MAX', 100),
    ),
    'metricsStoreUrl' => getenv('RUNTIME_METRICS_STORE_URL') ?: '',
    'retry' => array(
        'baseSeconds' => getenv('RUNTIME_RETRY_BASE_SECONDS'),
        'factor' => getenv('RUNTIME_RETRY_FACTOR'),
        'maxBackoffSeconds' => getenv('RUNTIME_RETRY_MAX_BACKOFF_SECONDS'),
        'maxAttempts' => getenv('RUNTIME_RETRY_MAX_ATTEMPTS'),
        'windowSeconds' => getenv('RUNTIME_RETRY_WINDOW_SECONDS'),
        'byKind' => $runtimeJsonMap('RUNTIME_RETRY_BY_KIND'),
        'limits' => array(
            'maxAttempts' => $runtimePositiveInt('RUNTIME_RETRY_LIMIT_MAX_ATTEMPTS', 20),
            'baseSeconds' => $runtimePositiveInt('RUNTIME_RETRY_LIMIT_BASE_SECONDS', 3600),
            'maxBackoffSeconds' => $runtimePositiveInt('RUNTIME_RETRY_LIMIT_MAX_BACKOFF_SECONDS', 86400),
        ),
    ),
);

return $config;
