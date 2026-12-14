<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * Workflow cascade limits (Workflows D-003).
 *
 * - maxChainDepth: how deep runs started by other runs' changes may nest; a run started by a person or a schedule
 *   has depth 0. Capped at the system maximum (CascadeLimits::SYSTEM_MAX_DEPTH, 10); default 5.
 */
$workflowMaxChainDepth = getenv('WORKFLOW_MAX_CHAIN_DEPTH');

// Validated, defaulted and capped in one place: CascadeLimits::capped.
$config['workflows'] = array(
    'maxChainDepth' => $workflowMaxChainDepth === false ? null : $workflowMaxChainDepth,
);

return $config;
