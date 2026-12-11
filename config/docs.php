<?php

/**
 * Docs AI settings. proactiveDailyBudgetUsd is the daily budget in USD for Clio's proactive runs on a doc that sets
 * none (Doc.aiDailyBudgetUsd, docs/architecture/docs/decisions.md D-016). Empty means no limit.
 */
$config['docs'] = array(
    'proactiveDailyBudgetUsd' => getenv('DOCS_PROACTIVE_DAILY_BUDGET_USD') ?: '',
);

return $config;
