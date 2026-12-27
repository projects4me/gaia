<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * Limits (PP-013, Limits D-001): the environment's default and maximum for each setting of the limits catalog
 * (core/libs/limits/LimitCatalog.php, which documents every key, its unit and its documented values).
 *
 * Per key:
 * - default: LIMIT_<KEY>, e.g. LIMIT_EXTERNAL_TOTAL_TIMEOUT_SECONDS for external.totalTimeoutSeconds.
 * - maximum: LIMIT_<KEY>_MAX, e.g. LIMIT_EXTERNAL_TOTAL_TIMEOUT_SECONDS_MAX.
 * Unset or empty means the catalog's value. A default above the maximum is lowered to it; a value that is not a
 * number of the key's unit is ignored. The Settings group `limits` overrides the default per installation.
 *
 * These are passed through unchecked: LimitCatalog validates them.
 */
$limitsEnv = function ($name) {
    $value = getenv($name);

    return $value === false || trim($value) === '' ? null : $value;
};

$limitsKeys = array(
    'external.connectTimeoutSeconds',
    'external.totalTimeoutSeconds',
    'external.responseBytes',
    'job.timeBudgetSeconds',
    'lease.durationSeconds',
    'retry.maxAttempts',
    'retry.windowSeconds',
    'backoff.baseSeconds',
    'backoff.factor',
    'backoff.maxSeconds',
    'circuit.pauseAfterFailures',
    'circuit.disableAfterFailures',
    'connection.concurrency',
    'workspace.externalConcurrency',
    'workflow.runsPerHour',
    'workflow.itemsPerRun',
    'workflow.processingMinutesPer12h',
    'chain.maxDepth',
    'chain.runsPer10Minutes',
    'inbound.payloadBytes',
    'queue.ceiling',
    'backpressure.webP95Ms',
    'backpressure.dbPoolPercent',
    'capacity.warnPercent',
    'capacity.ceilingPercent',
    'agent.health.maxLoadPerCpu',
    'agent.health.staleSeconds',
    'agent.retry.contentionMinutes',
    'agent.retry.serviceDownMinutes',
    'agent.retry.serviceDownMaxMinutes',
    'agent.retry.rearmMinutes',
    'agent.retry.maxRetries',
    'agent.retry.windowMinutes',
    'agent.blocker.windowMinutes',
);

// The environment variables the limits had before the catalog (Limits D-003): still read, as the config layer, when
// the LIMIT_<KEY> variable is not set. key => [default variable, maximum variable].
$limitsLegacy = array(
    'external.connectTimeoutSeconds' => array('INTEGRATIONS_HTTP_CONNECT_TIMEOUT_SECONDS', 'INTEGRATIONS_HTTP_MAX_TIMEOUT_SECONDS'),
    'external.totalTimeoutSeconds' => array('INTEGRATIONS_HTTP_TIMEOUT_SECONDS', 'INTEGRATIONS_HTTP_MAX_TIMEOUT_SECONDS'),
    'external.responseBytes' => array('INTEGRATIONS_HTTP_MAX_RESPONSE_BYTES', 'INTEGRATIONS_HTTP_MAX_RESPONSE_BYTES_CEILING'),
    'job.timeBudgetSeconds' => array('RUNTIME_DEFAULT_TIME_BUDGET_SECONDS', null),
    'lease.durationSeconds' => array('RUNTIME_LEASE_SECONDS', null),
    'retry.maxAttempts' => array('RUNTIME_RETRY_MAX_ATTEMPTS', 'RUNTIME_RETRY_LIMIT_MAX_ATTEMPTS'),
    'retry.windowSeconds' => array('RUNTIME_RETRY_WINDOW_SECONDS', null),
    'backoff.baseSeconds' => array('RUNTIME_RETRY_BASE_SECONDS', 'RUNTIME_RETRY_LIMIT_BASE_SECONDS'),
    'backoff.factor' => array('RUNTIME_RETRY_FACTOR', null),
    'backoff.maxSeconds' => array('RUNTIME_RETRY_MAX_BACKOFF_SECONDS', 'RUNTIME_RETRY_LIMIT_MAX_BACKOFF_SECONDS'),
    'connection.concurrency' => array('RUNTIME_CONNECTION_CONCURRENCY_CAP', null),
    'workflow.itemsPerRun' => array('RUNTIME_LOOP_MAX_ITEMS', null),
    'chain.maxDepth' => array('WORKFLOW_MAX_CHAIN_DEPTH', null),
    'chain.runsPer10Minutes' => array('WORKFLOW_CHAIN_BUDGET', null),
);

// The values the limits had before the catalog (agaia-5811): this install keeps them until the environment or Settings
// says otherwise, so moving the limits onto the catalog changes no behaviour. key => [default, maximum]; null keeps the
// catalog's documented value (Reliability §3). Raise or lower them with LIMIT_<KEY> and LIMIT_<KEY>_MAX.
$limitsKept = array(
    'external.connectTimeoutSeconds' => array(null, 60),
    'external.totalTimeoutSeconds' => array(null, 60),
    'job.timeBudgetSeconds' => array(null, 86400),
    'lease.durationSeconds' => array(null, 86400),
    'backoff.maxSeconds' => array(null, 86400),
);

$config['limits'] = array();
foreach ($limitsKeys as $limitsKey) {
    // Same naming as LimitCatalog::envName(): camelCase words split by "_", dots become "_".
    $limitsName = 'LIMIT_' . strtoupper(str_replace('.', '_', preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $limitsKey)));
    $config['limits'][$limitsKey] = array(
        'default' => $limitsEnv($limitsName)
            ?? (isset($limitsLegacy[$limitsKey][0]) ? $limitsEnv($limitsLegacy[$limitsKey][0]) : null)
            ?? ($limitsKept[$limitsKey][0] ?? null),
        'maximum' => $limitsEnv($limitsName . '_MAX')
            ?? (isset($limitsLegacy[$limitsKey][1]) ? $limitsEnv($limitsLegacy[$limitsKey][1]) : null)
            ?? ($limitsKept[$limitsKey][1] ?? null),
    );
}

return $config;
