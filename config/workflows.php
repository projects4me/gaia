<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * Workflow cascade limits (Workflows D-003).
 *
 * Chain depth and the chain budget are limits of the catalog (chain.maxDepth, chain.runsPer10Minutes; config/limits.php, where
 * WORKFLOW_MAX_CHAIN_DEPTH and WORKFLOW_CHAIN_BUDGET are still read as the config layer).
 *
 * - chainWindowMinutes: the window of the chain budget (default 10).
 * - maxRunSteps: the most steps one run takes, counted across jobs, resumes and timers (default 500).
 */
$workflowChainWindow = getenv('WORKFLOW_CHAIN_WINDOW_MINUTES');
$workflowMaxRunSteps = getenv('WORKFLOW_MAX_RUN_STEPS');

// Validated, defaulted and capped in one place: CascadeLimits.
$config['workflows'] = array(
    'chainWindowMinutes' => $workflowChainWindow === false ? null : $workflowChainWindow,
    'maxRunSteps' => $workflowMaxRunSteps === false ? null : $workflowMaxRunSteps,
);

return $config;
