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
);

$config['limits'] = array();
foreach ($limitsKeys as $limitsKey) {
    // Same naming as LimitCatalog::envName(): camelCase words split by "_", dots become "_".
    $limitsName = 'LIMIT_' . strtoupper(str_replace('.', '_', preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $limitsKey)));
    $config['limits'][$limitsKey] = array(
        'default' => $limitsEnv($limitsName),
        'maximum' => $limitsEnv($limitsName . '_MAX'),
    );
}

return $config;
