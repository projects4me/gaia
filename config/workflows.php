<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * Workflow cascade limits (Workflows D-003).
 *
 * - maxChainDepth: how deep runs started by other runs' changes may nest; a run started by a person or a schedule
 *   has depth 0. Capped at the system maximum (CascadeLimits::SYSTEM_MAX_DEPTH, 10); default 5.
 * - chainBudget: the most runs a chain may create within chainWindowMinutes (default 20 in 10 minutes).
 * - maxRunSteps: the most steps one run takes, counted across jobs, resumes and timers (default 500).
 */
$workflowMaxChainDepth = getenv('WORKFLOW_MAX_CHAIN_DEPTH');
$workflowChainBudget = getenv('WORKFLOW_CHAIN_BUDGET');
$workflowChainWindow = getenv('WORKFLOW_CHAIN_WINDOW_MINUTES');
$workflowMaxRunSteps = getenv('WORKFLOW_MAX_RUN_STEPS');

// Validated, defaulted and capped in one place: CascadeLimits::capped.
$config['workflows'] = array(
    'maxChainDepth' => $workflowMaxChainDepth === false ? null : $workflowMaxChainDepth,
    'chainBudget' => $workflowChainBudget === false ? null : $workflowChainBudget,
    'chainWindowMinutes' => $workflowChainWindow === false ? null : $workflowChainWindow,
    'maxRunSteps' => $workflowMaxRunSteps === false ? null : $workflowMaxRunSteps,
);

return $config;
